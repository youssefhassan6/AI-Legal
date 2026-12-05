<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:0;background-color:#FFFFFF;">
@php
    // كتلة واحدة عمداً: صيغة @php() السطرية تُخطئ تحليل الأقواس المتداخلة
    // (مثل embed(public_path(...))) فتبتلع الكتلة التالية وتترك $headerTitle
    // غير معرّف — عطلٌ كامنٌ ظهر حين صُيّر القالب مباشرةً لمسار EWS.
    //
    // SMTP يضمّن الشعار عبر $message؛ EWS يمرّر $logoCid صراحةً (غالباً null)
    // فيظهر اسم المكتب نصاً بلا صورة. ?? يتحمّل غياب المتغيّر بلا تنبيه.
    $logoCid = ($logoCid ?? null) ?: (isset($message) ? $message->embed(public_path('images/logo-zco.jpeg')) : null);
    $headerLines = preg_split('/\r\n|\r|\n/', trim($header));
    $headerTitle = array_shift($headerLines) ?? '';
    $headerTagline = implode("\n", $headerLines);
@endphp
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#FFFFFF;padding:28px 12px;" dir="rtl">
  <tr><td align="center">
    <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;">

      <!-- الترويسة -->
      <tr><td style="padding:0 6px 14px;">
        <table role="presentation" cellpadding="0" cellspacing="0" dir="rtl"><tr>
          <td style="width:44px;height:44px;text-align:center;vertical-align:middle;">@if($logoCid)<img src="{{ $logoCid }}" alt="Z&amp;Co." width="44" style="display:block;border-radius:12px;">@endif</td>
          <td style="padding-right:12px;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
            <div style="font-size:16px;font-weight:bold;color:#1E2044;">{{ $headerTitle }}</div>
            @if($headerTagline !== '')
            <div style="font-size:11px;color:#8B8FAE;">{!! nl2br(e($headerTagline)) !!}</div>
            @endif
          </td>
        </tr></table>
      </td></tr>

      <!-- البطاقة -->
      <tr><td style="background-color:#ffffff;border:1px solid #E4E5F0;border-top:4px solid #982568;border-radius:14px;padding:28px 30px;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
        <div style="font-size:15px;line-height:2;color:#1E2044;text-align:right;">{!! nl2br(e($bodyText)) !!}</div>
        @if(!empty($attachmentTitles))
        <div style="margin-top:22px;padding-top:16px;border-top:1px solid #EEEEF5;">
          <div style="font-size:12px;font-weight:bold;color:#474B6E;margin-bottom:8px;">📎 المرفقات</div>
          @foreach($attachmentTitles as $title)
          <div style="display:inline-block;font-size:12px;color:#6A1646;background-color:#F4E4EE;border:1px solid #E3C2D6;border-radius:8px;padding:5px 12px;margin:0 0 6px 6px;">{{ $title }}.pdf</div>
          @endforeach
        </div>
        @endif
      </td></tr>

      <!-- التوقيع المؤسسي -->
      @if(trim($signature) !== '')
      <tr><td style="padding:18px 12px 0;font-family:'Segoe UI',Tahoma,Arial,sans-serif;font-size:13px;color:#474B6E;text-align:right;line-height:1.9;">
        {!! nl2br(e($signature)) !!}
      </td></tr>
      @endif

      <!-- التذييل -->
      <tr><td style="padding:20px 10px 0;text-align:center;font-family:'Segoe UI',Tahoma,Arial,sans-serif;font-size:11px;color:#8B8FAE;line-height:1.8;">
        @if($logoCid)<img src="{{ $logoCid }}" alt="{{ $headerTitle }}" width="120" style="display:block;margin:0 auto 10px;">@endif
        {!! nl2br(e($footer)) !!}
      </td></tr>

    </table>
  </td></tr>
</table>
</body>
</html>
