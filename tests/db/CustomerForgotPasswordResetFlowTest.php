<?php
/**
 * rec_id: REC-0100
 * intent_id: TI-0100
 * decision: no_observation
 * cited OBS: none (matched_observations empty; OBS-0016/0024/0025/0029/0031/0042 explicitly excluded as unrelated per reconciliation reasoning)
 *
 * Verifies the reconciled behavior for TI-0100 (Reset Password Confirmation email flow):
 * clicking 'Forget Password' + submitting the account email persists a reset token
 * (proxy for the confirmation email dispatch), following the reset link and submitting
 * a new password updates the persisted password_hash and clears the token, and the
 * customer can subsequently log in with the new credentials.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;

class CustomerForgotPasswordResetFlowTest extends TestCase
{
    /** @var \PDO */
    private $pdo;

    /** @var Client */
    private $client;

    private $email;
    private $originalPassword;
    private $newPassword = 'Sentinel#Reset2026!';
    private $customerTable;
    private $baseUrl;

    protected function setUp(): void
    {
        foreach (['MAGENTO_BASE_URL', 'TEST_PRIMARY_USER_EMAIL', 'TEST_PRIMARY_USER_PASSWORD',
                  'TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/') . '/';
        $this->email = $_ENV['TEST_PRIMARY_USER_EMAIL'];
        $this->originalPassword = $_ENV['TEST_PRIMARY_USER_PASSWORD'];
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->customerTable = $prefix . 'customer_entity';

        try {
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['TEST_DB_HOST'], $_ENV['TEST_DB_NAME']);
            $this->pdo = new \PDO($dsn, $_ENV['TEST_DB_USER'], $_ENV['TEST_DB_PASS'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => true,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);
    }

    private function getFormKey(string $path): string
    {
        $resp = $this->client->get($path);
        $body = (string) $resp->getBody();
        if (preg_match('/name="form_key"[^>]*value="([^"]+)"/s', $body, $m)) {
            return $m[1];
        }
        $this->fail("Could not locate form_key on page: {$path}");
    }

    private function fetchCustomerRow(string $email): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, rp_token, rp_token_created_at, password_hash FROM {$this->customerTable} WHERE email = :email LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function fetchCustomerById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT rp_token, rp_token_created_at, password_hash FROM {$this->customerTable} WHERE entity_id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    private function submitForgotPassword(string $email): void
    {
        $formKey = $this->getFormKey('customer/account/forgotpassword');
        $this->client->post('customer/account/forgotpasswordpost', [
            'form_params' => ['email' => $email, 'form_key' => $formKey],
        ]);
    }

    private function submitResetPassword(int $customerId, string $token, string $newPassword): int
    {
        $this->client->get('customer/account/createPassword/?token=' . $token . '&id=' . $customerId);
        $formKey = $this->getFormKey('customer/account/createPassword/?token=' . $token . '&id=' . $customerId);
        $resp = $this->client->post('customer/account/resetPasswordPost', [
            'form_params' => [
                'id' => $customerId,
                'token' => $token,
                'password' => $newPassword,
                'password_confirmation' => $newPassword,
                'form_key' => $formKey,
            ],
        ]);
        return $resp->getStatusCode();
    }

    public function testForgotPasswordEmailDispatchAndPasswordResetUpdatesCustomerRecord(): void
    {
        $baseline = $this->fetchCustomerRow($this->email);
        if ($baseline === null) {
            $this->markTestSkipped("Test customer {$this->email} not found in {$this->customerTable}.");
        }
        $customerId = (int) $baseline['entity_id'];
        $originalHash = $baseline['password_hash'];

        // Step 1: click 'Forget Password' and submit mandatory credential (email)
        $this->submitForgotPassword($this->email);

        // Step 2: assert the reset token backing the confirmation email link was persisted
        $afterRequest = $this->fetchCustomerById($customerId);
        $this->assertNotEmpty(
            $afterRequest['rp_token'],
            'rp_token must be persisted on customer_entity for the reset confirmation email link to be valid'
        );
        $this->assertNotNull(
            $afterRequest['rp_token_created_at'],
            'rp_token_created_at must be set when the Reset Password Confirmation email is dispatched'
        );
        $resetToken = $afterRequest['rp_token'];

        // Step 3: follow the reset link and set a new password
        $resetStatus = $this->submitResetPassword($customerId, $resetToken, $this->newPassword);
        $this->assertContains($resetStatus, [200, 302], 'Password reset submission must succeed (redirect or 200 confirmation)');

        // Step 4: assert the password was actually updated and the token cleared
        $afterReset = $this->fetchCustomerById($customerId);
        $this->assertNotSame(
            $originalHash,
            $afterReset['password_hash'],
            'password_hash must change in customer_entity after a successful password reset'
        );
        $this->assertTrue(
            empty($afterReset['rp_token']),
            'rp_token must be cleared from customer_entity once the password has been successfully reset'
        );

        // Step 5: assert the customer can log in with the new credentials
        $formKey = $this->getFormKey('customer/account/login');
        $loginResp = $this->client->post('customer/account/loginPost', [
            'form_params' => [
                'login' => ['username' => $this->email, 'password' => $this->newPassword],
                'form_key' => $formKey,
            ],
        ]);
        $this->assertSame(302, $loginResp->getStatusCode(), 'Login with the new password must redirect on success');
        $location = $loginResp->getHeaderLine('Location');
        $this->assertStringNotContainsStringIgnoringCase(
            'login',
            $location,
            'A successful login must not redirect back to the login page'
        );
    }

    protected function tearDown(): void
    {
        if (!$this->pdo || !$this->client) {
            return;
        }
        try {
            // Restore the account's original password so subsequent test runs are idempotent.
            $row = $this->fetchCustomerRow($this->email);
            if ($row !== null) {
                $customerId = (int) $row['entity_id'];
                $this->submitForgotPassword($this->email);
                $afterRequest = $this->fetchCustomerById($customerId);
                if (!empty($afterRequest['rp_token'])) {
                    $this->submitResetPassword($customerId, $afterRequest['rp_token'], $this->originalPassword);
                }
            }
        } catch (\Throwable $e) {
            // Best-effort cleanup; do not fail the suite on teardown issues.
        }
    }
}
