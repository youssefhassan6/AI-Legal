<?php

namespace App\Services\Ews;

use App\Mail\CharacterEmail;
use App\Models\OutboxEmail;
use App\Services\DocumentPdf;
use App\Services\Mailboxes;
use RuntimeException;

/**
 * يرسل رسالة outbox عبر EWS بدل SMTP: يصيّر قالب CharacterEmail نفسه (نفس
 * الترويسة والتذييل والتوقيع) ويسلّمه إلى EwsClient بحساب صندوق الشخصية.
 *
 * يُبقى القالب مشتركاً مع مسار SMTP عمداً — المتدرب يرى الرسالة نفسها أياً
 * كانت القناة. الشعار المضمَّن يُحذف في EWS (يظهر اسم المكتب نصاً في الترويسة)؛
 * تضمينه كمرفق ContentId تحسينٌ لاحق موثَّق، لا شرط لعمل الأنبوب.
 *
 * $clientFactory قابل للحقن كي تُختبر البنية دون شبكة.
 */
class EwsMailer
{
    /** @var callable(array):EwsClient */
    private $clientFactory;

    public function __construct(?callable $clientFactory = null)
    {
        $this->clientFactory = $clientFactory ?? fn (array $ews): EwsClient => new EwsClient(
            $ews['endpoint'],
            $ews['username'],
            $ews['password'],
            $ews['verify'],
        );
    }

    /**
     * @param array<int,array> $documents  مستندات المرفقات (id,title,content)
     */
    public function send(OutboxEmail $item, array $documents): void
    {
        $ews = Mailboxes::ewsFor($item->from_email);

        if (! $ews) {
            // في وضع EWS، عنوان بلا اعتماد لا يمكن إرساله — نرفع لِيُعيد
            // dispatchDue الصف إلى الطابور بدل ابتلاع الفشل بصمت.
            throw new RuntimeException("no EWS mailbox configured for sender [{$item->from_email}]");
        }

        $mail = new CharacterEmail($item, $documents);
        $data = $mail->viewData();
        $data['logoCid'] = null; // EWS: بلا صورة مضمَّنة (اسم المكتب نصٌّ في الترويسة)

        $html = view('emails.character', $data)->render();

        $attachments = array_map(fn ($doc) => [
            'name' => $doc['title'] . '.pdf',
            'content' => DocumentPdf::render($doc),
        ], array_values($documents));

        $client = ($this->clientFactory)($ews);
        $client->sendMessage($mail->subjectLine(), $html, $item->to_email, $attachments);
    }
}
