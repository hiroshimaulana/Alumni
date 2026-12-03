<?php

require_once __DIR__ . '/../services/MailtrapService.php';

class MailtrapTester {
    private int $passed = 0;
    private int $failed = 0;

    private function assert(string $name, bool $cond, string $detail = ''): void {
        if ($cond) {
            echo " [PASS] {$name}\n";
            $this->passed++;
        } else {
            echo " [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
            $this->failed++;
        }
    }

    public function run(): void {
        echo "========================================================\n";
        echo "  MailtrapService Unit Tests (Mocked HTTP Transport)    \n";
        echo "========================================================\n\n";

        $logFile = tempnam(sys_get_temp_dir(), 'mailtrap_test_log_');
        $baseCfg = [
            'api_token'    => 'test-secret-token-123',
            'sender_email' => 'no-reply@istanbul.edu.tr',
            'sender_name'  => 'MIS Alumni Portal',
            'inbox_id'     => '123456',
            'use_sandbox'  => true,
        ];

        // 1. 200 OK — HTML/text, attachment, custom_variables
        $captured = null;
        $svcOk = new MailtrapService($baseCfg, function (string $url, array $headers, string $body) use (&$captured): array {
            $captured = ['url' => $url, 'headers' => $headers, 'body' => json_decode($body, true)];
            return [
                'status' => 200,
                'body'   => json_encode(['success' => true, 'message_ids' => ['0c7fd939-02cf-11ed-88c2-0a58a9feac02']]),
            ];
        }, $logFile);

        $res = $svcOk->sendEmail([
            'to'               => [['email' => 'student@alumni.edu', 'name' => 'Sam Carter']],
            'subject'          => 'Welcome',
            'text'             => 'Plain text',
            'html'             => '<p>HTML body</p>',
            'category'         => 'Integration Test',
            'custom_variables' => ['user_id' => '42'],
            'attachments'      => [[
                'content'     => base64_encode('Hello'),
                'filename'    => 'hello.txt',
                'type'        => 'text/plain',
                'disposition' => 'attachment',
            ]],
        ]);

        $this->assert(
            '200 OK sends to Sandbox URL with Bearer & Api-Token headers and returns message_ids',
            $res['success'] === true
            && $res['status'] === 200
            && $res['message_ids'] === ['0c7fd939-02cf-11ed-88c2-0a58a9feac02']
            && $captured['url'] === 'https://sandbox.api.mailtrap.io/api/send/123456'
            && in_array('Authorization: Bearer test-secret-token-123', $captured['headers'], true)
            && in_array('Api-Token: test-secret-token-123', $captured['headers'], true)
            && ($captured['body']['attachments'][0]['filename'] ?? '') === 'hello.txt'
            && ($captured['body']['custom_variables']['user_id'] ?? '') === '42'
        );

        // 2. 200 OK — Hosted template UUID + template_variables (transactional endpoint)
        $prodCaptured = null;
        $prodCfg = array_merge($baseCfg, ['use_sandbox' => false]);
        $svcTemplate = new MailtrapService($prodCfg, function (string $url, array $headers, string $body) use (&$prodCaptured): array {
            $prodCaptured = ['url' => $url, 'body' => json_decode($body, true)];
            return ['status' => 200, 'body' => '{"success":true,"message_ids":["tpl-msg-1"]}'];
        }, $logFile);

        $tplRes = $svcTemplate->sendEmail([
            'to'                 => 'alumni@alumni.edu',
            'template_uuid'      => 'b81aabcd-1a1e-41cf-91b6-eca0254b3d96',
            'template_variables' => ['user.name' => 'Alex Rivera'],
        ]);
        $this->assert(
            '200 OK template payload targets transactional endpoint with template_uuid & template_variables',
            $tplRes['message_ids'] === ['tpl-msg-1']
            && $prodCaptured['url'] === 'https://send.api.mailtrap.io/api/send'
            && ($prodCaptured['body']['template_uuid'] ?? '') === 'b81aabcd-1a1e-41cf-91b6-eca0254b3d96'
            && ($prodCaptured['body']['template_variables']['user.name'] ?? '') === 'Alex Rivera'
        );

        // 3. 401 Unauthorized — throws MailtrapException & logs failure without token
        $svc401 = new MailtrapService($baseCfg, fn(): array => [
            'status' => 401,
            'body'   => '{"errors":["Unauthorized"]}',
        ], $logFile);

        $caught401 = null;
        try {
            $svc401->sendEmail(['to' => 'student@alumni.edu', 'subject' => 'Test', 'text' => 'Hi']);
        } catch (MailtrapException $e) {
            $caught401 = $e;
        }
        $logContent = file_exists($logFile) ? (string)file_get_contents($logFile) : '';
        $this->assert(
            '401 Unauthorized throws MailtrapException(401) and logs error without leaking API token',
            $caught401 !== null
            && $caught401->getStatusCode() === 401
            && $caught401->getErrors() === ['Unauthorized']
            && str_contains($logContent, 'status=401')
            && !str_contains($logContent, 'test-secret-token-123')
        );

        // 4. 422 Validation Error — throws MailtrapException(422) with errors array
        $svc422 = new MailtrapService($baseCfg, fn(): array => [
            'status' => 422,
            'body'   => json_encode(['success' => false, 'errors' => ["'to' is required", 'Invalid email']]),
        ], $logFile);

        $caught422 = null;
        try {
            $svc422->sendEmail(['to' => 'student@alumni.edu', 'subject' => 'Test', 'text' => 'Hi']);
        } catch (MailtrapException $e) {
            $caught422 = $e;
        }
        $this->assert(
            '422 Validation Error throws MailtrapException(422) with parsed errors array',
            $caught422 !== null
            && $caught422->getStatusCode() === 422
            && $caught422->getErrors() === ["'to' is required", 'Invalid email']
        );

        // 5. notifySafely() — unconfigured or failing transport returns false without throwing
        $svcUnconfigured = new MailtrapService(['api_token' => '', 'sender_email' => 'a@b.com'], null, $logFile);
        $this->assert(
            'notifySafely() returns false when unconfigured and when upstream errors occur',
            $svcUnconfigured->notifySafely(['to' => 'student@alumni.edu', 'subject' => 'X', 'text' => 'Y']) === false
            && $svc422->notifySafely(['to' => 'student@alumni.edu', 'subject' => 'X', 'text' => 'Y']) === false
        );

        @unlink($logFile);

        echo "\n--------------------------------------------------------\n";
        echo "Results: {$this->passed} Passed, {$this->failed} Failed\n";
        echo "========================================================\n";

        if ($this->failed > 0) {
            exit(1);
        }
    }
}

(new MailtrapTester())->run();
