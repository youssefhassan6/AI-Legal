<?php

namespace App\Services;

use RuntimeException;

/**
 * فشل كتابة على الـ Agent، حاملاً رمز الحالة وجسم الرد كما هما.
 *
 * الرمز والجسم يجب أن يعبرا إلى اللوحة بلا ترجمة: 409 على نسخة قديمة يحمل
 * `current_revision` الذي يعيد به المحرر فتح المحاكاة، و422 على النشر يحمل
 * `gaps` كاملة. تحويل ذلك إلى رسالة نصية واحدة يفقد المشرف ما يحتاجه للتصرف.
 */
class AgentWriteException extends RuntimeException
{
    public function __construct(
        string $message,
        private int $status,
        private array $payload = [],
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        // 5xx من الـ Agent يصل اللوحة 502: الخدمة غير متاحة، لا طلب خاطئ.
        return $this->status >= 500 ? 502 : $this->status;
    }

    public function payload(): array
    {
        return $this->payload;
    }
}
