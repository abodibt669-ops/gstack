<?php
// ============================================================
//  lang/ar.php — Arabic translations.
//  Key = the English text exactly as it appears in the code or in a
//  template's {{t:...}} marker. Keep :placeholders (:count, :days ...) as they
//  are; they can move anywhere in the Arabic sentence.
//  tests/i18n_tests.php fails if a key used anywhere is missing here.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

return [
    // --- brand, layout, navigation ---------------------------------------
    'Wagti'                     => 'وقتي',
    'WAGTI.'                    => 'وقتي.',
    'Your time. Your court.'    => 'وقتك. ملعبك.',
    'Wagti. All rights reserved.' => 'وقتي. جميع الحقوق محفوظة.',
    'Wagti - book football, padel, basketball, volleyball and tennis courts across Riyadh in seconds.'
        => 'وقتي - احجز ملاعب كرة القدم والبادل وكرة السلة والطائرة والتنس في الرياض خلال ثوانٍ.',
    'Skip to content'           => 'انتقل إلى المحتوى',
    'Main'                      => 'الرئيسية',
    'Home'                      => 'الرئيسية',
    'Courts'                    => 'الملاعب',
    'My Bookings'               => 'حجوزاتي',
    'My bookings'               => 'حجوزاتي',
    'My Courts'                 => 'ملاعبي',
    'My courts'                 => 'ملاعبي',
    'Admin'                     => 'الإدارة',
    'Logout'                    => 'خروج',
    'Login'                     => 'دخول',
    'Log in'                    => 'تسجيل الدخول',
    'Register'                  => 'حساب جديد',

    // --- page titles -----------------------------------------------------
    'Book a court'              => 'احجز ملعب',
    'Checkout'                  => 'الدفع',
    'Admin Dashboard'           => 'لوحة الإدارة',
    'Admin dashboard'           => 'لوحة الإدارة',
    'Edit booking'              => 'تعديل الحجز',
    'All bookings'              => 'كل الحجوزات',
    'Add court'                 => 'إضافة ملعب',
    'Edit court'                => 'تعديل الملعب',
    'List a court'              => 'أضف ملعبك',
    'List a new court'          => 'أضف ملعب جديد',

    // --- home ------------------------------------------------------------
    "Riyadh's sports courts, in one place" => 'ملاعب الرياض، في مكان واحد',
    'Book the court.'           => 'احجز الملعب.',
    'Own the hour.'             => 'والساعة لك.',
    'Wagti is the fastest way to book a sports court near you — football, padel, basketball, volleyball and tennis, all in one place. Compare prices and reserve in seconds.'
        => 'وقتي أسرع طريقة تحجز فيها ملعب قريب منك — كرة قدم، بادل، كرة سلة، طائرة وتنس، كلها في مكان واحد. قارن الأسعار واحجز خلال ثوانٍ.',
    'Find a court'              => 'ابحث عن ملعب',
    'Any sport'                 => 'أي رياضة',
    'Budget per hour'           => 'الميزانية للساعة',
    'Any price'                 => 'أي سعر',
    'Find courts →'             => 'ابحث عن ملعب ←',
    'Confirmed instantly — no phone calls, no waiting for a callback.'
        => 'تأكيد فوري — بدون اتصالات ولا انتظار رد.',
    'At a glance'               => 'نظرة سريعة',
    'Sports'                    => 'رياضات',
    'Riyadh districts'          => 'أحياء في الرياض',
    'Starting from'             => 'تبدأ من',
    'FOOTBALL'                  => 'كرة القدم',
    'PADEL'                     => 'بادل',
    'BASKETBALL'                => 'كرة السلة',
    'VOLLEYBALL'                => 'الكرة الطائرة',
    'TENNIS'                    => 'تنس',
    'BOOK IN SECONDS'           => 'احجز في ثوانٍ',
    'Featured courts'           => 'ملاعب مميزة',

    // --- sports & statuses ----------------------------------------------
    'Football'                  => 'كرة القدم',
    'Padel'                     => 'بادل',
    'Basketball'                => 'كرة السلة',
    'Volleyball'                => 'الكرة الطائرة',
    'Tennis'                    => 'تنس',
    'Available'                 => 'متاح',
    'Maintenance'               => 'صيانة',
    'Under maintenance'         => 'تحت الصيانة',
    'Confirmed'                 => 'مؤكد',
    'Pending'                   => 'بانتظار الدفع',
    'Cancelled'                 => 'ملغي',
    'Listed'                    => 'معروض',
    'Not listed'                => 'غير معروض',
    'Not visible to players'    => 'غير ظاهر للاعبين',

    // --- courts listing & booking ----------------------------------------
    'All courts'                => 'كل الملاعب',
    'All sports'                => 'كل الرياضات',
    'Max price (SAR/hr)'        => 'أعلى سعر (ر.س للساعة)',
    'Filter'                    => 'تصفية',
    'Book'                      => 'احجز',
    'SAR'                       => 'ر.س',
    'SAR/hr'                    => 'ر.س للساعة',
    'No courts match your filter. Try widening the price or choosing another sport.'
        => 'ما فيه ملاعب تطابق البحث. جرّب سعر أعلى أو رياضة ثانية.',
    'Date'                      => 'التاريخ',
    'Start time'                => 'وقت البداية',
    'End time'                  => 'وقت النهاية',
    'Estimated total:'          => 'الإجمالي التقريبي:',
    'Confirm booking'           => 'تأكيد الحجز',
    'Court not found or unavailable.' => 'الملعب غير موجود أو غير متاح.',
    'Back to courts'            => 'رجوع للملاعب',
    'Back'                      => 'رجوع',
    'This time slot is already booked. Please choose another time.'
        => 'هذا الوقت محجوز. اختر وقتًا آخر.',
    'This time slot is already booked.' => 'هذا الوقت محجوز.',
    'This court is under maintenance. Please cancel the booking instead.'
        => 'الملعب تحت الصيانة. الرجاء إلغاء الحجز بدلًا من تعديله.',
    'Booking moved.'            => 'تم نقل الحجز.',
    'You were signed out because the password on this account was changed. Please log in again.'
        => 'تم تسجيل خروجك لأن كلمة المرور لهذا الحساب تغيّرت. سجّل دخولك مرة ثانية.',
    'The time for this booking has passed, so it can no longer be paid. It has been cancelled.'
        => 'وقت هذا الحجز فات، فما يمكن دفعه الحين. تم إلغاؤه.',
    'Your hold on this time ran out after :minutes minutes without payment, so the booking was cancelled and nothing was charged. Book the time again if it is still free.'
        => 'انتهت مدة حجزك المؤقت بعد :minutes دقيقة بدون دفع، فتم إلغاء الحجز وما انخصم منك شي. احجز الوقت من جديد إذا كان لسا متاح.',
    'Too many new accounts from this connection. Please try again in an hour.'
        => 'تم إنشاء حسابات كثيرة من هذا الاتصال. حاول مرة ثانية بعد ساعة.',
    'You were signed out after a while without activity. Please log in again.'
        => 'تم تسجيل خروجك بعد فترة بدون نشاط. سجّل دخولك مرة ثانية.',
    'You already have :count unpaid bookings waiting. Pay for one in My Bookings, or wait :minutes minutes for them to lapse, before booking another.'
        => 'عندك :count حجوزات غير مدفوعة بالانتظار. ادفع واحد منها من حجوزاتي، أو انتظر :minutes دقيقة حتى تنتهي، قبل ما تحجز غيرها.',
    'A paid booking can be moved but keeps its length. To change how long it is, cancel it and book again.'
        => 'الحجز المدفوع تقدر تنقله لوقت ثاني بنفس المدة. لو تبي تغيّر المدة، ألغه واحجز من جديد.',
    'Booking not found.'        => 'الحجز غير موجود.',

    // --- slot validation -------------------------------------------------
    'Please choose a valid date.'                     => 'اختر تاريخًا صحيحًا.',
    'Please choose a valid start and end time.'       => 'اختر وقت بداية ونهاية صحيحين.',
    'Bookings start and end on the hour or half hour.' => 'الحجوزات تبدأ وتنتهي على الساعة أو نصف الساعة.',
    'End time must be after start time.'              => 'وقت النهاية لازم يكون بعد وقت البداية.',
    'You cannot book a date in the past.'             => 'ما تقدر تحجز تاريخ فات.',
    'You can only book up to :days days ahead.'       => 'تقدر تحجز حتى :days يوم مقدمًا فقط.',
    'A single booking can be at most :hours hours.'   => 'الحجز الواحد أقصاه :hours ساعات.',

    // --- my bookings -----------------------------------------------------
    'You have no bookings yet.' => 'ما عندك حجوزات للحين.',
    'Browse courts'             => 'تصفح الملاعب',
    'and reserve your first slot.' => 'واحجز أول موعد لك.',
    'Court'                     => 'الملعب',
    'Time'                      => 'الوقت',
    'Total'                     => 'الإجمالي',
    'Status'                    => 'الحالة',
    'Actions'                   => 'إجراءات',
    'Edit'                      => 'تعديل',
    'Cancel'                    => 'إلغاء',
    'Cancel this booking?'      => 'تبي تلغي هذا الحجز؟',
    'Past'                      => 'منتهي',
    'Pay now'                   => 'ادفع الآن',
    'Booking cancelled.'        => 'تم إلغاء الحجز.',
    'That booking could not be cancelled. It may already be cancelled.'
        => 'ما قدرنا نلغي الحجز. يمكن أنه ملغي من قبل.',

    // --- payment ---------------------------------------------------------
    'Test checkout'             => 'دفع تجريبي',
    'Confirm & pay'             => 'أكّد وادفع',
    'Amount due'                => 'المبلغ المستحق',
    'This is a simulated checkout — no real card is charged. In live mode this step is replaced by the secure Moyasar payment page (mada / Visa / Apple Pay).'
        => 'هذا دفع تجريبي — ما راح يُخصم شيء من أي بطاقة. في التشغيل الفعلي تُستبدل هذه الخطوة بصفحة الدفع الآمنة من ميسّر (مدى / فيزا / Apple Pay).',
    'Pay'                       => 'ادفع',
    'Simulate a failed payment' => 'محاكاة دفع فاشل',
    'This booking is already paid.' => 'هذا الحجز مدفوع مسبقًا.',
    'This booking can no longer be paid.' => 'ما عاد يمكن دفع هذا الحجز.',
    'Online payment is temporarily unavailable. Please try again later.'
        => 'الدفع الإلكتروني غير متاح مؤقتًا. حاول مرة ثانية لاحقًا.',
    'Could not start payment right now. Please try again.'
        => 'ما قدرنا نبدأ الدفع الحين. حاول مرة ثانية.',
    'Payment was not completed. You can try again from My Bookings.'
        => 'ما اكتمل الدفع. تقدر تحاول مرة ثانية من حجوزاتي.',
    'Sorry — that slot was taken while your payment was processing. It has been cancelled; you have not kept a confirmed booking.'
        => 'نعتذر — انحجز هذا الوقت أثناء معالجة دفعك. تم إلغاء الحجز ولم يبقَ لك حجز مؤكد.',
    'Payment confirmed — your court is booked. See you on the pitch!'
        => 'تم الدفع — ملعبك محجوز. نشوفك في الملعب!',

    // --- login / register ------------------------------------------------
    'Email'                     => 'البريد الإلكتروني',
    'Password'                  => 'كلمة المرور',
    'New here?'                 => 'جديد هنا؟',
    'Create an account'         => 'أنشئ حساب',
    'Create your account'       => 'أنشئ حسابك',
    'Full name'                 => 'الاسم الكامل',
    'Phone'                     => 'الجوال',
    'Password (min 8 characters)' => 'كلمة المرور (8 أحرف على الأقل)',
    'Create account'            => 'إنشاء الحساب',
    'Already have an account?'  => 'عندك حساب؟',
    'Too many failed attempts. Please wait :minutes minutes and try again.'
        => 'محاولات فاشلة كثيرة. انتظر :minutes دقيقة وحاول مرة ثانية.',
    'Incorrect email or password.' => 'البريد أو كلمة المرور غير صحيحة.',
    'Please enter your full name (2-100 characters).' => 'اكتب اسمك الكامل (من 2 إلى 100 حرف).',
    'Please enter a valid email address.' => 'اكتب بريد إلكتروني صحيح.',
    'Please enter a Saudi mobile number in the form 05XXXXXXXX.' => 'اكتب رقم جوال سعودي بالصيغة 05XXXXXXXX.',
    'Password must be at least 8 characters.' => 'كلمة المرور لازم تكون 8 أحرف على الأقل.',
    'Password is too long.'     => 'كلمة المرور طويلة جدًا.',
    'This email is already registered. Try logging in.' => 'هذا البريد مسجّل من قبل. جرّب تسجيل الدخول.',
    'Your session expired, or this form was submitted from another site. Please go back and try again.'
        => 'انتهت الجلسة، أو أُرسل النموذج من موقع آخر. ارجع وحاول مرة ثانية.',

    // --- owner -----------------------------------------------------------
    'Courts listed'             => 'الملاعب المعروضة',
    'Upcoming bookings'         => 'الحجوزات القادمة',
    'Earned (SAR)'              => 'الأرباح (ر.س)',
    'Your courts'               => 'ملاعبك',
    'Player'                    => 'اللاعب',
    'Court listed — players can book it now.' => 'تمت إضافة الملعب — يقدر اللاعبين يحجزونه الحين.',
    'No courts yet — add your first one to start taking bookings.'
        => 'ما عندك ملاعب للحين — أضف أول ملعب وابدأ تستقبل الحجوزات.',
    'No upcoming bookings yet.' => 'ما فيه حجوزات قادمة للحين.',

    // --- admin -----------------------------------------------------------
    'Customers'                 => 'العملاء',
    'Confirmed bookings'        => 'الحجوزات المؤكدة',
    'Revenue (SAR)'             => 'الإيرادات (ر.س)',
    'Manage courts'             => 'إدارة الملاعب',
    'ID'                        => 'الرقم',
    'Name'                      => 'الاسم',
    'Customer'                  => 'العميل',
    'Sport'                     => 'الرياضة',
    'Location'                  => 'الموقع',
    'Price/hr'                  => 'السعر/ساعة',
    'Price per hour (SAR)'      => 'السعر للساعة (ر.س)',
    'Visible'                   => 'الظهور',
    'Court name'                => 'اسم الملعب',
    'Save changes'              => 'حفظ التعديلات',
    'Back to dashboard'         => 'رجوع للوحة التحكم',
    'Delete'                    => 'حذف',
    'Unlist'                    => 'إخفاء',
    'Publish'                   => 'نشر',
    'Permanently delete this record?' => 'تبي تحذف هذا السجل نهائيًا؟',
    'Hide this court from players? Existing bookings are unaffected.'
        => 'تخفي الملعب عن اللاعبين؟ الحجوزات الحالية ما تتأثر.',
    'Delete this court? Its past bookings will also be removed.'
        => 'تحذف هذا الملعب؟ راح تنحذف حجوزاته السابقة معه.',
    'Court added.'              => 'تمت إضافة الملعب.',
    'Court updated.'            => 'تم تحديث الملعب.',
    'Court deleted.'            => 'تم حذف الملعب.',
    'Court not found.'          => 'الملعب غير موجود.',
    'That court no longer exists.' => 'هذا الملعب لم يعد موجودًا.',
    'That court could not be updated.' => 'ما قدرنا نحدّث الملعب.',
    'Court published — players can find it again.' => 'تم نشر الملعب — اللاعبين يقدرون يشوفونه مرة ثانية.',
    'Court unlisted. Existing bookings are unaffected; it just stops appearing to players.'
        => 'تم إخفاء الملعب. الحجوزات الحالية ما تتأثر؛ بس ما عاد يظهر للاعبين.',
    'This court has :count upcoming booking(s). Cancel them first, or set the court to maintenance instead.'
        => 'لهذا الملعب :count حجز قادم. ألغها أولًا، أو حوّل الملعب إلى صيانة بدلًا من حذفه.',
    'Booking deleted.'          => 'تم حذف الحجز.',
    'That booking no longer exists.' => 'هذا الحجز لم يعد موجودًا.',
    'That booking was not cancelled. It may already be cancelled.'
        => 'ما تم إلغاء الحجز. يمكن أنه ملغي من قبل.',
    'Court name is required (up to 100 characters).' => 'اسم الملعب مطلوب (حتى 100 حرف).',
    'Please choose a sport from the list.' => 'اختر رياضة من القائمة.',
    'Location is required (up to 150 characters).' => 'الموقع مطلوب (حتى 150 حرف).',
    'Price must be a number greater than zero.' => 'السعر لازم يكون رقم أكبر من صفر.',
    'Please choose a valid status.' => 'اختر حالة صحيحة.',

    // --- phone code step (verify.php, includes/otp.php) -------------------
    'Enter the code'            => 'أدخل الرمز',
    'We sent a 6-digit code to' => 'أرسلنا رمزًا من 6 أرقام إلى',
    'Verification code'         => 'رمز التحقق',
    'Verify'                    => 'تحقق',
    'Send a new code'           => 'أرسل رمزًا جديدًا',
    'Send a new code.'          => 'اطلب رمزًا جديدًا.',
    'Test mode'                 => 'وضع التجربة',
    'No text message was sent. Your code is' => 'ما انرسلت رسالة نصية. رمزك هو',
    'Your Wagti code is :code. It expires in :minutes minutes. Never share it with anyone.'
        => 'رمزك في وقتي هو :code. ينتهي خلال :minutes دقائق. لا تعطيه لأي أحد.',
    'New code sent.'            => 'أرسلنا رمزًا جديدًا.',
    'Your Wagti password reset code is :code. It expires in :minutes minutes. If you did not ask for it, ignore this message and never share the code.'
        => 'رمز استعادة كلمة المرور في وقتي هو :code. ينتهي خلال :minutes دقائق. إذا ما طلبته، تجاهل الرسالة ولا تعطي الرمز لأي أحد.',
    'Please wait :seconds seconds before asking for another code.'
        => 'انتظر :seconds ثانية قبل ما تطلب رمزًا ثانيًا.',
    'Too many codes sent. Please try again in an hour.'
        => 'طلبت رموزًا كثيرة. حاول مرة ثانية بعد ساعة.',
    'We could not send a code right now. Please try again.'
        => 'ما قدرنا نرسل الرمز الحين. حاول مرة ثانية.',
    'Verified'                  => 'تم التحقق',
    'Your number is confirmed. Welcome to Wagti!' => 'تم تأكيد رقمك. أهلًا بك في وقتي!',
    'Not a match'               => 'الرمز غير صحيح',
    'Tries left: :count'        => 'المحاولات المتبقية: :count',
    'No tries left. Send a new code.' => 'خلصت المحاولات. اطلب رمزًا جديدًا.',
    'No tries left.'            => 'خلصت المحاولات.',
    'Enter all 6 digits.'       => 'أدخل الأرقام الستة كلها.',
    'This code has expired.'    => 'انتهت صلاحية الرمز.',
    'No code is waiting.'       => 'ما فيه رمز بانتظارك.',
    'No code is waiting. Send a new code.' => 'ما فيه رمز بانتظارك. اطلب رمزًا جديدًا.',
    'Something went wrong. Please try again.' => 'صار خطأ. حاول مرة ثانية.',
    'Paste code'                => 'لصق الرمز',
    'Resend in :time'           => 'إعادة الإرسال بعد :time',
    'Long-press the boxes to paste.' => 'اضغط مطولًا على الخانات للّصق.',
    'Continue'                  => 'متابعة',

    // --- forgotten password (forgot.php, reset_code.php, reset_password.php) ---
    'Forgot your password?'     => 'نسيت كلمة المرور؟',
    'Enter the email you signed up with. If it has a Wagti account, we will text a 6-digit code to the phone number on it.'
        => 'اكتب البريد الإلكتروني اللي سجّلت فيه. إذا له حساب في وقتي، راح نرسل رمزًا من 6 أرقام برسالة نصية إلى رقم الجوال المسجّل فيه.',
    'Send code'                 => 'أرسل الرمز',
    'Back to log in'            => 'الرجوع لتسجيل الدخول',
    'Choose a new password'     => 'اختر كلمة مرور جديدة',
    'At least 8 characters. Every other device signed in to this account will be signed out.'
        => '8 أحرف على الأقل. أي جهاز ثاني داخل على هذا الحساب راح يتم تسجيل خروجه.',
    'New password'              => 'كلمة المرور الجديدة',
    'Type it again'             => 'اكتبها مرة ثانية',
    'Save new password'         => 'احفظ كلمة المرور الجديدة',
    'Resetting a password by text message is not available yet. Please contact us to reset it.'
        => 'استعادة كلمة المرور برسالة نصية غير متاحة حاليًا. تواصل معنا وبنساعدك.',
    'Code accepted'             => 'تم قبول الرمز',
    'Now choose a new password.' => 'اختر الحين كلمة مرور جديدة.',
    'If that email has a Wagti account, we sent a 6-digit code by text message to the phone number on it.'
        => 'إذا كان لهذا البريد حساب في وقتي، أرسلنا رمزًا من 6 أرقام برسالة نصية إلى رقم الجوال المسجّل فيه.',
    'That reset has expired. Please start again.' => 'انتهت مهلة الاستعادة. ابدأ من جديد.',
    'The two passwords do not match.' => 'كلمتا المرور غير متطابقتين.',
    'Your password was changed and you are signed in. Any other device signed in to this account was signed out.'
        => 'تم تغيير كلمة المرور وتسجيل دخولك. وأي جهاز ثاني كان داخل على الحساب تم تسجيل خروجه.',

    // --- the opening on the home page (wording from the owner's design) ---
    'WAGTI'                     => 'وقتي',
    'Pick your sport and step in' => 'اختر رياضتك وادخل الملعب',
    'Choose a sport'            => 'اختر الرياضة',
    'Scroll down to the ball'   => 'انزل لين الكورة',
    'Book your court'           => 'احجز ملعبك',
    'Tap a court to turn it, then book it.' => 'اضغط على أي ملعب وحرّكه بإصبعك، وبعدها احجزه.',
    'Drag to turn the court'    => 'حرّك الملعب بإصبعك',
    'Close'                     => 'إغلاق',
    'Book this court'           => 'احجز هذا الملعب',
    'All'                       => 'الكل',

    // --- group booking and the waiting list ---
    'Waiting list' => 'قائمة الانتظار',
    'When one of these times frees up, you get a text and a note at the top of the site. Whoever books it first has it.' => 'إذا فضى أي وقت من هذي الأوقات توصلك رسالة وتنبيه أعلى الموقع، واللي يحجز أول ياخذه.',
    'Send this link to your friends' => 'أرسل هذا الرابط لأصحابك',
    'Copied' => 'تم النسخ',
    'Copy' => 'نسخ',
    'Send on WhatsApp' => 'أرسله بالواتساب',
    'A time you were waiting for is free now' => 'وقت كنت تنتظره صار متاح الحين',
    'Want this time if it frees up?' => 'تبي هذا الوقت لو فضى؟',
    'Join the waiting list and we will text you the moment someone cancels.' => 'سجّل في قائمة الانتظار ونرسل لك رسالة أول ما أحد يلغي.',
    'Join the waiting list' => 'سجّل في قائمة الانتظار',
    'Who pays?' => 'مين يدفع؟',
    'Splitting? You pay your share now and get a link for your friends to pay theirs. The court is booked once everyone has paid.' => 'بتقسمونها؟ تدفع نصيبك الحين وياخذ رابط ترسله لأصحابك يدفعون نصيبهم. ينحجز الملعب إذا دفع الكل.',
    'Book it now' => 'احجزه الحين',
    'Group booking' => 'الحجز الجماعي',
    'Organiser' => 'المنظّم',
    'Each share' => 'نصيب كل لاعب',
    'of' => 'من',
    'places paid' => 'أماكن مدفوعة',
    'Each player pays their own share. The court is booked once every place is paid for.' => 'كل لاعب يدفع نصيبه، وينحجز الملعب إذا انْدفعت كل الأماكن.',
    'You\'re on the waiting list. We\'ll text you the moment this time frees up, and it will show at the top of the site.' => 'تم تسجيلك في قائمة الانتظار. نرسل لك رسالة أول ما يفضى هذا الوقت، ويطلع لك تنبيه أعلى الموقع.',
    'You\'re already on the waiting list for this time.' => 'أنت مسجّل من قبل في قائمة الانتظار لهذا الوقت.',
    'You can wait for up to :count times at once. Remove one in My Bookings first.' => 'تقدر تنتظر :count أوقات بالكثير في نفس الوقت. شيل واحد من حجوزاتي أول.',
    'Good news: this time is free now. Book it below.' => 'خبر حلو: هذا الوقت صار متاح الحين. احجزه تحت.',
    'This time has already started.' => 'هذا الوقت بدأ خلاص.',
    'A group booking needs at least :minutes minutes before the game for friends to pay. Book it for yourself, or pick a later time.' => 'الحجز الجماعي يحتاج :minutes دقيقة على الأقل قبل المباراة عشان يدفع أصحابك. احجزه لنفسك أو اختر وقت أبعد.',
    'Just me, I pay it all' => 'أنا بس، أدفع المبلغ كامل',
    'Split between :count players' => 'نقسمه بين :count لاعبين',
    'A group booking can\'t be moved. Cancel it and book again if the time has to change.' => 'الحجز الجماعي ما ينقل لوقت ثاني. ألغه واحجز من جديد إذا لازم يتغير الوقت.',
    'This group booking link is not valid.' => 'رابط الحجز الجماعي هذا غير صالح.',
    'Your share is already paid.' => 'نصيبك مدفوع من قبل.',
    'Every place in this group is paid for.' => 'كل الأماكن في هذي المجموعة مدفوعة.',
    'The last places are being paid for right now. Try again in a few minutes.' => 'فيه أحد قاعد يدفع عن آخر الأماكن الحين. جرّب بعد كم دقيقة.',
    'The time to pay for this group has passed.' => 'انتهى وقت الدفع لهذي المجموعة.',
    'This group booking is already confirmed.' => 'هذا الحجز الجماعي مؤكد من قبل.',
    'This group booking can no longer be paid.' => 'ما عاد ينفع الدفع لهذا الحجز الجماعي.',
    ':count places' => ':count أماكن',
    'organiser' => 'المنظّم',
    'Everyone has paid. This booking is confirmed.' => 'الكل دفع. الحجز مؤكد.',
    'This group booking was cancelled.' => 'هذا الحجز الجماعي انلغى.',
    'The organiser has not paid their share yet. The link works once they have.' => 'المنظّم ما دفع نصيبه للحين. الرابط يشتغل بعد ما يدفع.',
    'Pay my share (:amount SAR)' => 'ادفع نصيبي (:amount ر.س)',
    'Friends can pay until' => 'يقدر أصحابك يدفعون لين',
    'The time for friends to pay has passed. If the open places are not paid for by' => 'انتهى وقت دفع الأصحاب. إذا ما انْدفعت الأماكن الباقية قبل',
    ', the booking is cancelled.' => '، ينلغي الحجز.',
    'Log in or create an account to pay your share.' => 'سجّل دخولك أو سوّ حساب عشان تدفع نصيبك.',
    'Pay for the :count open places (:amount SAR)' => 'ادفع عن الأماكن الباقية :count (:amount ر.س)',
    'Your share is paid.' => 'نصيبك مدفوع.',
    'Join my game at :court on :date, :time. Pay your share (:amount SAR) here:' => 'تعال العب معنا في :court يوم :date، :time. ادفع نصيبك (:amount ر.س) من هنا:',
    'No one yet' => 'ولا أحد للحين',
    'Payment was not completed. You can try again from the group booking.' => 'ما اكتمل الدفع. تقدر تحاول مرة ثانية من صفحة الحجز الجماعي.',
    'Payment confirmed. Everyone has paid, so the court is booked. See you on the pitch!' => 'تم الدفع. الكل دفع وانحجز الملعب. نشوفك في الملعب!',
    'Your share is paid. Now send the link below to your friends so they can pay theirs.' => 'دفعت نصيبك. الحين أرسل الرابط اللي تحت لأصحابك عشان يدفعون نصيبهم.',
    'Your share is paid. The booking is confirmed once everyone has paid.' => 'دفعت نصيبك. يتأكد الحجز إذا دفع الكل.',
    'Sorry — that slot was taken while your payment was processing. The group booking was cancelled.' => 'نعتذر — الوقت انحجز وأنت تدفع، فانلغى الحجز الجماعي.',
    'Your payment came in after the group was closed, so it does not hold a place. It is on record.' => 'دفعتك وصلت بعد ما انقفلت المجموعة، فما حجزت لك مكان. الدفعة مسجّلة عندنا.',
    'This payment can no longer be made. Open the group booking to see what is still open.' => 'ما عاد ينفع هذا الدفع. افتح صفحة الحجز الجماعي وشوف وش باقي.',
    'Removed from the waiting list.' => 'انشلت من قائمة الانتظار.',
    'That time is no longer on your waiting list.' => 'هذا الوقت ما عاد في قائمة انتظارك.',
    'Open' => 'افتح',
    'Friends paying' => 'الأصحاب يدفعون',
    'Cancel this group booking? Everyone who paid a share is told by text.' => 'تلغي هذا الحجز الجماعي؟ كل اللي دفعوا نصيبهم توصلهم رسالة.',
    'Group: :paid of :players paid' => 'جماعي: :paid من :players دفعوا',
    'Your share: :amount' => 'نصيبك: :amount',
    'Free now' => 'متاح الحين',
    'Waiting' => 'تنتظر',
    'Remove' => 'شيل',
    'Wagti: everyone has paid. Your group booking at :court, :when, is confirmed.' => 'وقتي: الكل دفع. حجزكم الجماعي في :court، :when، تأكد.',
    'Wagti: not every place was paid in time, so the group booking at :court, :when, was cancelled.' => 'وقتي: ما انْدفعت كل الأماكن في وقتها، فانلغى الحجز الجماعي في :court، :when.',
    'Wagti: the group booking at :court, :when, could not be kept: the time was taken.' => 'وقتي: ما قدرنا نثبت الحجز الجماعي في :court، :when، لأن الوقت انحجز.',
    'Wagti: the group booking at :court, :when, was cancelled.' => 'وقتي: انلغى الحجز الجماعي في :court، :when.',
    'Wagti: not everyone paid by the deadline for :court, :when. You can pay for the open places in My Bookings before the booking is cancelled.' => 'وقتي: مو الكل دفع قبل الموعد لـ :court، :when. تقدر تدفع عن الأماكن الباقية من حجوزاتي قبل ما ينلغي الحجز.',
    'Wagti: the time you were waiting for is free: :court, :when. Book it before someone else does.' => 'وقتي: الوقت اللي تنتظره صار متاح: :court، :when. احجزه قبل غيرك.',
];
