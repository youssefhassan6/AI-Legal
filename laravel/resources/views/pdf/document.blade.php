<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8">
<style>
    body { font-family: xbriyaz; color: #1E2044; font-size: 12pt; line-height: 2; }
    .letterhead { border-bottom: 2.5px solid #982568; padding-bottom: 10px; margin-bottom: 6px; }
    .firm { font-size: 16pt; font-weight: bold; color: #1E2044; }
    .firm-sub { font-size: 9pt; color: #8B8FAE; }
    .doc-title { background-color: #F4E4EE; border: 1px solid #E3C2D6; border-radius: 6px; padding: 8px 14px; font-size: 14pt; font-weight: bold; color: #6A1646; margin: 14px 0; text-align: center; }
    .content { text-align: right; }
    .footer-note { margin-top: 24px; padding-top: 8px; border-top: 1px solid #ddd; font-size: 8.5pt; color: #999; text-align: center; }
    .letterhead-logo { width: 60px; }
</style>
</head>
<body>
    <div class="letterhead">
        <table width="100%" dir="rtl"><tr>
            <td class="letterhead-logo"><img src="{{ public_path('images/logo-zco.jpeg') }}" width="50"></td>
            <td class="firm">الزمخشري ومشاركوه</td>
            <td align="left" class="firm-sub">ملف القضية: نزاع عقد توريد<br>سري — للاستخدام التدريبي</td>
        </tr></table>
    </div>
    <div class="doc-title">{{ $doc['title'] }}</div>
    <div class="content">{!! nl2br(e($doc['content'])) !!}</div>
    <div class="footer-note">وثيقة صادرة عن برنامج المحاكاة التدريبية — الزمخشري ومشاركوه</div>
</body>
</html>
