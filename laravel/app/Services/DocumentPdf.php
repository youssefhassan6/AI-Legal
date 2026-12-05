<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;

class DocumentPdf
{
    /**
     * يولّد PDF عربياً لمستند القضية ويخزنه مؤقتاً (يُعاد استخدامه بين الرسائل).
     */
    public static function render(array $doc): string
    {
        $path = self::path($doc);

        if (Storage::exists($path)) {
            return Storage::get($path);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'directionality' => 'rtl',
            'default_font' => 'xbriyaz',
            'margin_top' => 18,
            'margin_bottom' => 16,
            'margin_left' => 16,
            'margin_right' => 16,
            'tempDir' => storage_path('app/mpdf'),
        ]);

        $mpdf->SetTitle($doc['title']);
        $mpdf->WriteHTML(view('pdf.document', ['doc' => $doc])->render());

        $bytes = $mpdf->OutputBinaryData();
        Storage::put($path, $bytes);

        return $bytes;
    }

    /**
     * مسار التخزين المؤقت: بالمحاكاة وببصمة المحتوى.
     *
     * كان `docs/{id}.pdf` وحده، وفيه عطبان صارا محقَّقين مع التأليف من اللوحة:
     * معرّف مثل `case_summary` وارد في قضيتين فيخدم ملفٌ واحد كلتيهما، وتعديل
     * نصّ مستند لا يولّد PDF جديداً فيبقى المتدرب يستلم النسخة القديمة إلى
     * الأبد. البصمة تحلّ الثانية، والمجلد يحلّ الأولى.
     */
    private static function path(array $doc): string
    {
        $sim = $doc['simulation_id'] ?? 'builtin';
        $revision = substr(
            sha1(($doc['title'] ?? '') . "\0" . ($doc['content'] ?? '')), 0, 8
        );

        return "docs/{$sim}/{$doc['id']}-{$revision}.pdf";
    }
}
