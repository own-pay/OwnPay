<?php
declare(strict_types=1);

namespace OwnPay\Service\System;

use OwnPay\Support\DateHelper;

/**
 * Service facilitating safe filesystem access with validation filters.
 *
 * Implements security checks to prevent path traversal exploits and validates
 * uploaded file extensions against a strict whitelist aligned with OWASP recommendations.
 */
final class FilesystemService
{
    /**
     * Directory path serving as the base root for all PRIVATE file operations (not web-accessible).
     *
     * @var string
     */
    private string $baseDir;

    /**
     * Directory path serving as the base root for PUBLIC uploads (web-accessible via /assets/uploads/...).
     *
     * @var string
     */
    private string $publicUploadsDir;

    /**
     * Whitelist of permitted upload file extensions.
     *
     * @var string[]
     */
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'pdf', 'zip']; // Keep it minimum as possible for security.

    /**
     * SVG elements that only draw. Anything able to host other markup or act as a link
     * (`script`, `foreignObject`, `a`, `iframe`, ...) is absent on purpose; animation
     * elements are checked so they cannot retarget an `href`.
     *
     * @var list<string>
     */
    private const SVG_ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'switch', 'view', 'title', 'desc', 'metadata', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textPath', 'image',
        'clipPath', 'mask', 'pattern', 'marker', 'linearGradient', 'radialGradient', 'stop',
        'animate', 'set', 'animateTransform', 'animateMotion', 'mpath',
        'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix',
        'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood',
        'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feImage', 'feMerge',
        'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting',
        'feSpotLight', 'feTile', 'feTurbulence',
    ];

    /**
     * Namespaces design tools write editor metadata into. Browsers do not render elements
     * in them, so they are kept to avoid rejecting ordinary Inkscape, Illustrator or Sketch
     * exports. XHTML and MathML are deliberately not listed.
     *
     * @var list<string>
     */
    private const SVG_METADATA_NAMESPACES = [
        'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
        'http://purl.org/dc/elements/1.1/',
        'http://creativecommons.org/ns#',
        'http://web.resource.org/cc/',
        'http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd',
        'http://www.inkscape.org/namespaces/inkscape',
        'http://www.bohemiancoding.com/sketch/ns',
    ];

    /**
     * Declared encodings that libxml and browsers decode to the same markup. For others, such as
     * UTF-7, browsers fall back to UTF-8 and can run a `<script>` that libxml saw as a comment.
     *
     * @var list<string>
     */
    private const SVG_ALLOWED_ENCODINGS = ['utf-8', 'us-ascii', 'iso-8859-1'];

    /** Embedded raster images an `<image>` or `<feImage>` may reference. */
    private const SVG_IMAGE_DATA_URI = '/^data:image\/(png|jpe?g|gif|webp);base64,/';

    /**
     * Initialises the filesystem service.
     *
     * @param string|null $baseDir          Private base folder absolute path. Defaults to the system storage directory.
     * @param string|null $publicUploadsDir Public uploads base folder absolute path. Defaults to `public/assets/uploads`.
     */
    public function __construct(?string $baseDir = null, ?string $publicUploadsDir = null)
    {
        $this->baseDir = $baseDir ?? dirname(__DIR__, 3) . '/storage';
        $this->publicUploadsDir = $publicUploadsDir ?? dirname(__DIR__, 3) . '/public/assets/uploads';
    }

    /**
     * Stores an uploaded file securely within the storage hierarchy.
     *
     * Validates file upload errors, cross-checks file extensions against the whitelist,
     * matches the file's binary signature (MIME type), and moves it to a structured target path.
     *
     * @param array{error: int, name: string, tmp_name: string} $file Associative array structure containing PHP upload metadata.
     * @param string $subDir Sub-directory path where the file should be deposited.
     * @return string Relative path referencing the newly stored file from the storage root.
     * @throws \RuntimeException If the upload contains errors, validation fails, or file transfer fails.
     */
    public function storeUpload(array $file, string $subDir = 'uploads'): string
    {
        $relative = $this->moveValidatedUpload($file, $this->baseDir, $subDir);
        return $relative;
    }

    /**
     * Stores an uploaded file securely under the PUBLIC web root, for assets that must be
     * directly reachable via `<img src>`/`<link href>` (gateway logos/QRs, brand logos,
     * favicons, staff avatars). Do NOT use this for sensitive uploads (e.g. dispute evidence) -
     * use {@see storeUpload()} for those so they stay outside the web root.
     *
     * Applies the exact same validation as {@see storeUpload()} (extension whitelist, MIME
     * signature check, SVG XSS/XXE screening).
     *
     * @param array{error: int, name: string, tmp_name: string} $file Associative array structure containing PHP upload metadata.
     * @param string $subDir Sub-directory path where the file should be deposited.
     * @return string Web-root-relative URL (leading slash) referencing the newly stored file, e.g. `/assets/uploads/gateways/2026/07/<hash>.png`.
     * @throws \RuntimeException If the upload contains errors, validation fails, or file transfer fails.
     */
    public function storePublicUpload(array $file, string $subDir = 'uploads'): string
    {
        $relative = $this->moveValidatedUpload($file, $this->publicUploadsDir, $subDir);
        return '/assets/uploads/' . $relative;
    }

    /**
     * Validates and moves an uploaded file into the given base directory, shared by both the
     * private ({@see storeUpload()}) and public ({@see storePublicUpload()}) storage paths.
     *
     * @param array{error: int, name: string, tmp_name: string} $file Associative array structure containing PHP upload metadata.
     * @param string $targetBaseDir Absolute path of the directory tree to store the file under.
     * @param string $subDir Sub-directory path where the file should be deposited.
     * @return string Path of the stored file, relative to $targetBaseDir.
     * @throws \RuntimeException If the upload contains errors, validation fails, or file transfer fails.
     */
    private function moveValidatedUpload(array $file, string $targetBaseDir, string $subDir): string
    {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Upload error: ' . $file['error']);
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new \RuntimeException("File type not allowed: .{$ext}");
        }

        // Verify MIME type matches extension to detect spoofing attempts
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        if (!is_string($mimeType)) {
            throw new \RuntimeException('Failed to determine file MIME type');
        }
        if (!$this->isMimeAllowed($mimeType, $ext)) {
            throw new \RuntimeException('File MIME type mismatch');
        }

        // Add SVG safety check to mitigate Stored XSS and XML attacks
        if ($ext === 'svg') {
            $svgContent = file_get_contents($file['tmp_name']);
            if ($svgContent === false || $this->isSvgMalicious($svgContent)) {
                throw new \RuntimeException('Malicious SVG content detected');
            }
        }

        $relativeDir = $subDir . '/' . DateHelper::yearMonthPath();
        $targetDir = $targetBaseDir . '/' . $relativeDir;
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $targetPath = $targetDir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            throw new \RuntimeException('Failed to move uploaded file');
        }

        return $relativeDir . '/' . $filename;
    }

    /**
     * Reads the complete contents of a file safely.
     *
     * Prevents path traversal vulnerabilities by enforcing canonical path checks.
     *
     * @param string $relativePath Path to target file relative to the storage directory.
     * @return string The raw contents of the target file.
     * @throws \RuntimeException If the file is missing or validation fails.
     */
    public function read(string $relativePath): string
    {
        $fullPath = $this->resolveSafe($relativePath);
        if (!file_exists($fullPath)) {
            throw new \RuntimeException('File not found');
        }
        return file_get_contents($fullPath) ?: '';
    }

    /**
     * Deletes a file safely from the filesystem.
     *
     * @param string $relativePath Path to target file relative to the storage directory.
     * @return bool True if deletion succeeded, false if target was missing or deletion failed.
     * @throws \RuntimeException If directory traversal attempts are detected.
     */
    public function delete(string $relativePath): bool
    {
        $fullPath = $this->resolveSafe($relativePath);
        if (file_exists($fullPath)) {
            return @unlink($fullPath);
        }
        return false;
    }

    /**
     * Validates whether a file exists at the specified path relative to the storage base.
     *
     * @param string $relativePath Path to target file relative to the storage directory.
     * @return bool True if file exists and traversal checks pass, false otherwise.
     */
    public function exists(string $relativePath): bool
    {
        try {
            return file_exists($this->resolveSafe($relativePath));
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Resolves a relative path to its absolute location while blocking traversal attempts.
     *
     * Asserts that the target absolute path resides strictly within the storage base directory.
     *
     * @param string $relativePath Relative path candidate.
     * @return string The validated absolute filesystem path.
     * @throws \RuntimeException If path validation fails or traversal is detected.
     */
    private function resolveSafe(string $relativePath): string
    {
        $fullPath = realpath($this->baseDir . '/' . $relativePath);
        if ($fullPath === false) {
            $fullPath = $this->baseDir . '/' . $relativePath;
            $normalized = str_replace(['../', '..\\'], '', $fullPath);
            if ($normalized !== $fullPath) {
                throw new \RuntimeException('Path traversal detected');
            }
            return $normalized;
        }

        $baseReal = realpath($this->baseDir);
        if ($baseReal === false || !str_starts_with($fullPath, $baseReal)) {
            throw new \RuntimeException('Path traversal detected');
        }

        return $fullPath;
    }

    /**
     * Cross-checks a resolved MIME type signature against an extension.
     *
     * @param string $mime Resolved MIME type of the file content.
     * @param string $ext Extension string to verify.
     * @return bool True if MIME matches the extension structure, false otherwise.
     */
    private function isMimeAllowed(string $mime, string $ext): bool
    {
        $allowed = [
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png'],
            'gif'  => ['image/gif'],
            'webp' => ['image/webp'],
            'svg'  => ['image/svg+xml'],
            'ico'  => ['image/x-icon', 'image/vnd.microsoft.icon', 'image/x-ico', 'image/icon'],
            'pdf'  => ['application/pdf'],
            'zip'  => ['application/zip', 'application/x-zip-compressed'],
        ];

        return in_array($mime, $allowed[$ext] ?? [], true);
    }

    /**
     * Decides whether an uploaded SVG could run script when opened directly.
     *
     * SVG uploads are served from the application's own origin, so an SVG opened as a
     * top-level document runs with full access to an admin's session. Substring checks are
     * not enough here: XML character references (`jav&#97;script:`), `<foreignObject>`
     * hosting XHTML, and `<animate>` rewriting an `href` all slip past them. The document
     * is therefore parsed, which decodes every reference, and checked against an
     * allowlist of elements, namespaces and link targets instead.
     *
     * @param string $content Raw SVG content.
     * @return bool True if the content must be rejected.
     */
    private function isSvgMalicious(string $content): bool
    {
        // DTDs enable entity expansion and external entity loading (XXE); logos never need them.
        $lower = strtolower($content);
        if (str_contains($lower, '<!doctype') || str_contains($lower, '<!entity')) {
            return true;
        }

        if (!class_exists(\DOMDocument::class)) {
            // Without a parser the content cannot be verified, so refuse it.
            return true;
        }

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $dom->loadXML($content, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // A non-UTF-8 encoding can hide a DOCTYPE from the byte check above.
        if (!$loaded || $dom->doctype !== null) {
            return true;
        }

        if ($dom->encoding !== null && !in_array(strtolower($dom->encoding), self::SVG_ALLOWED_ENCODINGS, true)) {
            return true;
        }

        $root = $dom->documentElement;
        if ($root === null || $root->localName !== 'svg' || !$this->isSvgNamespace($root->namespaceURI)) {
            return true;
        }

        // An xml-stylesheet processing instruction can pull in XSLT, which runs with the document's origin.
        $instructions = (new \DOMXPath($dom))->query('//processing-instruction()');
        if ($instructions === false || $instructions->length > 0) {
            return true;
        }

        foreach ($dom->getElementsByTagName('*') as $element) {
            if (!$this->isSvgElementAllowed($element)) {
                return true;
            }

            if ($element->localName === 'style' && $this->isUnsafeCss($element->textContent)) {
                return true;
            }

            foreach ($element->attributes as $attribute) {
                if ($this->isSvgAttributeUnsafe($element, $attribute)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Treats a missing namespace as SVG so hand-written files without `xmlns` are still checked
     * against the element allowlist instead of being waved through.
     */
    private function isSvgNamespace(?string $namespace): bool
    {
        return $namespace === null || $namespace === 'http://www.w3.org/2000/svg';
    }

    private function isSvgElementAllowed(\DOMElement $element): bool
    {
        if ($this->isSvgNamespace($element->namespaceURI)) {
            return in_array($element->localName, self::SVG_ALLOWED_ELEMENTS, true);
        }

        return in_array($element->namespaceURI, self::SVG_METADATA_NAMESPACES, true)
            || str_starts_with((string) $element->namespaceURI, 'http://ns.adobe.com/');
    }

    private function isSvgAttributeUnsafe(\DOMElement $element, \DOMAttr $attribute): bool
    {
        $name = strtolower($attribute->localName ?? '');
        // Browsers ignore whitespace and control characters inside a URL scheme.
        $value = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $attribute->value));

        if (str_starts_with($name, 'on')) {
            return true;
        }

        if ($name === 'href') {
            if (str_starts_with($value, '#')) {
                return false;
            }
            $embedsImage = in_array($element->localName, ['image', 'feImage'], true);
            return !($embedsImage && preg_match(self::SVG_IMAGE_DATA_URI, $value) === 1);
        }

        // `<animate attributeName="href" values="javascript:...">` turns a harmless link target
        // into script after the static checks have run.
        if ($name === 'attributename' && str_ends_with($value, 'href')) {
            return true;
        }

        if ($name === 'style' && $this->isUnsafeCss($value)) {
            return true;
        }

        foreach (['javascript:', 'vbscript:', 'data:text/html', 'data:application/', 'data:image/svg'] as $scheme) {
            if (str_contains($value, $scheme)) {
                return true;
            }
        }

        return false;
    }

    private function isUnsafeCss(string $css): bool
    {
        $css = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $css));
        // A backslash starts a CSS escape, which can spell any of the others (`@\69mport`).
        foreach (['\\', '@import', 'javascript:', 'vbscript:', 'expression(', '-moz-binding', 'behavior:'] as $needle) {
            if (str_contains($css, $needle)) {
                return true;
            }
        }

        return false;
    }
}
