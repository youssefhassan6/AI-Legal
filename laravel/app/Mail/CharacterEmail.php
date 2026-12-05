<?php

namespace App\Mail;

use App\Models\OutboxEmail;
use App\Models\Setting;
use App\Services\DocumentPdf;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class CharacterEmail extends Mailable
{
    public function __construct(
        private OutboxEmail $item,
        private array $documents = [],
    ) {
    }

    public function envelope(): Envelope
    {
        $prefix = trim(Setting::chromeValues()['email_subject_prefix']);
        $subject = $this->item->subject;

        if ($prefix !== '' && ! str_starts_with($subject, $prefix)) {
            $subject = "{$prefix} {$subject}";
        }

        // عنوان الشخصية إن وُجد، وإلا العنوان الافتراضي: الصفوف التي سبقت
        // إضافة العمود، والعناوين غير المعرَّفة في config/mailboxes.php، يجب
        // أن تُرسَل لا أن تفشل.
        return new Envelope(
            from: new Address(
                $this->item->from_email ?: config('mail.from.address'),
                $this->item->from_name
            ),
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.character',
            text: 'emails.character_text',
            with: $this->viewData(),
        );
    }

    /**
     * بيانات القالب في مكان واحد ليتقاسمها مسار SMTP (هذا الـ Mailable) ومسار
     * EWS (EwsMailer يصيّر نفس القالب بنفس المحتوى فوق 443). التطابق مقصود:
     * المتدرب يجب أن يرى الرسالة نفسها أياً كانت آلية النقل.
     */
    public function viewData(): array
    {
        $chrome = Setting::chromeValues();

        return [
            'bodyText' => $this->item->body,
            'attachmentTitles' => array_column($this->documents, 'title'),
            'header' => $chrome['email_header'],
            'footer' => $chrome['email_footer'],
            'signature' => $chrome['email_signature'],
        ];
    }

    /** الموضوع مع بادئته — يحتاجه EwsMailer دون بناء مغلّف كامل. */
    public function subjectLine(): string
    {
        return $this->envelope()->subject;
    }

    public function attachments(): array
    {
        return collect($this->documents)->map(fn ($doc) =>
            Attachment::fromData(fn () => DocumentPdf::render($doc), "{$doc['title']}.pdf")
                ->withMime('application/pdf')
        )->all();
    }
}
