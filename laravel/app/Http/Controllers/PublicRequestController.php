<?php

namespace App\Http\Controllers;

use App\Models\Trainee;
use App\Models\TraineeRequest;
use Illuminate\Http\Request;

/**
 * نقطة الدخول العامّة الوحيدة: زائر يترك بريده ليطلب الانضمام للمحاكاة.
 *
 * هذا المسار يواجه الإنترنت بلا مصادقة، فالأمن فيه بنيوي لا تجميلي:
 *  - throttle على المسار (routes/web.php) يحدّ من القصف بمعدّل ثابت لكل IP.
 *  - honeypot: حقل خفي يملؤه الآليون؛ امتلاؤه يعني نجاحاً صامتاً بلا إنشاء.
 *  - لا تعداد (enumeration): الرد واحد أياً كان — بريد موجود مسبقاً أو طلب
 *    معلّق أو جديد — كي لا تكشف الصفحة من هو مسجَّل ومن ليس كذلك.
 *  - منع التكرار: طلب معلّق واحد لكل بريد؛ إعادة الإرسال لا تُراكم صفوفاً.
 * لا يُعاد للزائر أي بيانات من النظام — فقط تأكيد استلام موحّد.
 */
class PublicRequestController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|string|email:rfc|max:190',
        ], [
            'email.email' => 'يرجى إدخال بريد إلكتروني صحيح.',
        ]);

        $confirm = [
            'ok' => true,
            'message' => 'تم استلام طلبك بنجاح. ستصل القضية الأولى إلى بريدك الإلكتروني بعد اعتماد الطلب.',
        ];

        // honeypot: حقل "website" خفيّ عن البشر. امتلاؤه سلوك آليّ — نعيد نفس
        // تأكيد النجاح دون إنشاء أي صف، فلا يتعلّم الآليّ أنه كُشف.
        if (filled($request->input('website'))) {
            return response()->json($confirm);
        }

        $email = strtolower(trim($data['email']));

        // منع التكرار وعدم التعداد معاً: إن كان البريد متدرباً فعلاً أو له طلب
        // معلّق، لا ننشئ صفاً جديداً — لكن الرد يبقى نجاحاً موحّداً كأنّه أُنشئ.
        $exists = Trainee::where('email', $email)->exists()
            || TraineeRequest::pending()->where('email', $email)->exists();

        if (! $exists) {
            TraineeRequest::create([
                'email' => $email,
                'status' => TraineeRequest::PENDING,
                'ip_address' => $request->ip(),
            ]);
        }

        // تأكيد موحّد — لا يكشف أي حالة داخلية.
        return response()->json($confirm);
    }
}
