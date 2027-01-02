<?php

declare(strict_types=1);

namespace Tests\Integration;

use OwnPay\Container;
use OwnPay\Controller\Checkout\PaymentLinkCheckoutController;
use OwnPay\Core\Database;
use OwnPay\Http\Request;

/**
 * POST /pay/{slug}/submit must enforce the same link rules as the GET page.
 */
final class PaymentLinkSubmitGuardTest extends IntegrationTestCase
{
    private const MERCHANT = 990001;

    private Database $db;
    private PaymentLinkCheckoutController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        if (!static::$dbAvailable) {
            $this->markTestSkipped('Database not available');
        }

        $this->db = Database::getInstance();
        $container = new Container();
        (require dirname(__DIR__, 2) . '/config/services.php')($container);
        $container->instance(Database::class, $this->db);

        $controller = $container->get(PaymentLinkCheckoutController::class);
        $this->assertInstanceOf(PaymentLinkCheckoutController::class, $controller);
        $this->controller = $controller;

        $this->cleanup();
        $this->db->execute(
            "INSERT INTO op_merchants (id, uuid, name, slug, email, status) VALUES (:id, UUID(), 'Guard Test', 'zz-guard', 'zz-guard@example.test', 'active')",
            ['id' => self::MERCHANT]
        );
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if (static::$dbAvailable) {
            $this->cleanup();
        }
        parent::tearDown();
    }

    private function cleanup(): void
    {
        foreach (['op_transactions', 'op_payment_links'] as $table) {
            $this->db->execute("DELETE FROM {$table} WHERE merchant_id = :m", ['m' => self::MERCHANT]);
        }
        $this->db->execute('DELETE FROM op_merchants WHERE id = :m', ['m' => self::MERCHANT]);
    }

    private function submit(string $slug, string $amount, int $maxUses = 1, int $useCount = 0, ?string $expiresAt = null): void
    {
        $this->db->execute(
            "INSERT INTO op_payment_links (merchant_id, uuid, slug, title, amount, is_amount_fixed, currency, max_uses, use_count, expires_at, status)
             VALUES (:m, UUID(), :slug, 'Guard', NULL, 0, 'BDT', :max, :used, :exp, 'active')",
            ['m' => self::MERCHANT, 'slug' => $slug, 'max' => $maxUses, 'used' => $useCount, 'exp' => $expiresAt]
        );
        $req = new Request([], ['amount' => $amount], ['REQUEST_METHOD' => 'POST']);
        $req->setRouteParams(['slug' => $slug]);
        $this->controller->submit($req);
    }

    /** @return list<array<string, mixed>> */
    private function transactions(): array
    {
        return $this->db->fetchAll('SELECT amount FROM op_transactions WHERE merchant_id = :m', ['m' => self::MERCHANT]);
    }

    public function testUsableLinkCreatesOneTransaction(): void
    {
        $this->submit('zz-open', '100.00');

        $this->assertCount(1, $this->transactions());
    }

    public function testExhaustedLinkCreatesNothing(): void
    {
        $this->submit('zz-used', '100.00', 1, 1);

        $this->assertCount(0, $this->transactions());
    }

    public function testExpiredLinkCreatesNothing(): void
    {
        $this->submit('zz-expired', '100.00', 0, 0, '2020-01-01 00:00:00');

        $this->assertCount(0, $this->transactions());
    }
}
