<?php

namespace App\Http\Controllers\Front;

use Carbon\Carbon;
use App\Models\User;
use App\Models\Business;
use App\Models\CityArea;
use App\Models\LegalPage;
use App\Models\UserDevice;
use Illuminate\View\View;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Models\Expert;
use App\Models\BusinessTiming;
use App\Models\BusinessSetting;
use App\Services\CreditService;
use App\Mail\ResetPasswordEmail;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Front\SendWhatsAppOtpRequest;
use App\Http\Requests\Front\VerifyWhatsAppOtpRequest;
use App\Models\BusinessCategory;
use App\Models\City;
use App\Services\WhatsAppOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Redirect;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{

    public $forgotPasswordTimeLimite = 15; // in minutes (Strict 15-minute token validity)
    function __construct() {}

    public function store(LoginRequest $request, ?string $business_slug = null)
    {
        $success = false;
        $message = 'Something Wrong!';
        $redirect = '';
        $data = array();

        try {
            $loginInput = trim($request->email);
            $user = User::with('getBusinessDetails:id,owner_id,name,business_image')
                ->where(function ($q) use ($loginInput) {
                    $q->where('email', $loginInput);
                    if (is_numeric($loginInput)) {
                        $q->orWhere('contact', $loginInput);
                    }
                })
                ->whereIn('role', ['Business', 'User'])
                ->first();

            if (!$user) {
                $message = 'User not found.';
            } elseif (!Hash::check($request['password'], $user->password)) {
                $message = 'Invalid Credentials!';
            } else {
                $fcmToken = $request->fcm_token ?? $request->notification_token;
                if (!empty($fcmToken)) {
                    $user->fcm_token = $fcmToken;
                    $user->notification_token = $fcmToken;
                    $user->save();

                    $deviceId = $request->device_id ?? md5($request->userAgent() ?? 'web');
                    $deviceName = $request->device_name ?? substr($request->userAgent() ?? 'Browser', 0, 50);
                    $platform = $request->platform ?? 'web';

                    \App\Models\UserDevice::updateOrCreate(
                        [
                            'user_id' => $user->id,
                            'device_id' => $deviceId,
                        ],
                        [
                            'fcm_token' => $fcmToken,
                            'platform' => $platform,
                            'device_name' => $deviceName,
                            'last_seen_at' => now(),
                            'is_active' => true,
                        ]
                    );
                }
                if ($user->role == 'Business' && $user->business_id == null) {
                    $business = Business::select('id', 'owner_id', 'name', 'business_image')
                        ->with(['businessSetting:id,business_id'])
                        ->where('owner_id', $user->id)
                        ->first();
                    $user->business_id = $business->id;
                    $user->save();
                    $user->getBusinessDetails = $business;
                }

                $request->authenticate();
                $request->session()->regenerate();

                // Enforce single device/browser login per user
                app(\App\Services\SessionLogoutService::class)->logoutOtherDevices($user->id);

                // If user contact is not verified, directly redirect to contact verification page
                $verificationTarget = app(\App\Services\ContactVerificationService::class)->getPendingVerificationTarget();
                if ($verificationTarget !== null) {
                    $redirect = route('verify.contact');
                }

                $success = true;
                $message = 'Login Successfully!';
            }
        } catch (\Exception $e) {
            $message = checkResponse($e);
        }
        return response()->json(['success' => $success, 'message' => $message, 'data' => $data, 'redirect' => $redirect]);
    }

    public function register(Request $request, WhatsAppOtpService $otpService, ?string $business_slug = null)
    {
        $success = false;
        $message = 'Something Wrong!';
        $redirect = Route('home');
        $data = array();

        try {
            DB::beginTransaction();
            $rules = [
                'first_name' => 'required|string|max:100',
                'last_name' => 'required|string|max:100',
                'email' => ['required', 'string', 'email:rfc', 'regex:/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/', 'max:191', 'unique:users,email'],
                'contact' => ['required', 'digits:10', 'regex:/^[6-9]\d{9}$/', 'unique:users,contact'],
                'password' => 'required|min:6',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) { // Validation fails
                $message = $validator->errors();
                // $message = $validator->errors()->first();
            } else if (!$otpService->isContactVerified($request->contact, $request->input('whatsapp_verification_token'), 'whatsapp', 'user')) {
                $message = [
                    'contact' => ['Please verify your contact number via WhatsApp OTP before completing registration.']
                ];
            } else {

                $insert = new User();
                $insert->first_name = $request->first_name;
                $insert->last_name = $request->last_name;
                $insert->email = $request->email;
                $insert->contact = $request->contact;
                $insert->is_contact_verify = 1;
                $referrerId = $request->referrer_business_id ?? null;
                if (empty($referrerId) && !empty($business_slug)) {
                    $referrerBusiness = Business::select('id')->where('slug', $business_slug)->first();
                    if ($referrerBusiness) {
                        $referrerId = $referrerBusiness->id;
                    }
                }
                $insert->referrer_business_id = $referrerId;
                $insert->password = Hash::make($request->password);

                $fcmToken = $request->fcm_token ?? $request->notification_token;
                if (!empty($fcmToken)) {
                    $insert->fcm_token = $fcmToken;
                    $insert->notification_token = $fcmToken;
                }
                $insert->save();

                if (!empty($fcmToken)) {
                    $deviceId = $request->device_id ?? md5($request->userAgent() ?? 'web');
                    $deviceName = $request->device_name ?? substr($request->userAgent() ?? 'Browser', 0, 50);
                    $platform = $request->platform ?? 'web';

                    \App\Models\UserDevice::updateOrCreate(
                        [
                            'user_id' => $insert->id,
                            'device_id' => $deviceId,
                        ],
                        [
                            'fcm_token' => $fcmToken,
                            'platform' => $platform,
                            'device_name' => $deviceName,
                            'last_seen_at' => now(),
                            'is_active' => true,
                        ]
                    );
                }

                if ($insert->referrer_business_id) {
                    \App\Models\BusinessCustomer::firstOrCreate([
                        'business_id' => $insert->referrer_business_id,
                        'customer_id' => $insert->id
                    ]);
                }

                Auth::logout();
                Auth::login($insert);

                $success = true;
                $message = 'User register successfully.';
                DB::commit();

                // Invalidate WhatsApp OTP verification token after successful user registration
                $otpService->consumeVerification($request->contact, 'whatsapp', 'user');
            }
        } catch (\Exception $e) {
            DB::rollBack();
            $message = checkResponse($e);
        }
        return response()->json(['success' => $success, 'message' => $message, 'data' => $data, 'redirect' => $redirect]);
    }

    public function forgotPassword(Request $request, ?string $business_slug = null)
    {
        $success = false;
        $message = 'Something Wrong!';
        $data = array();
        $redirect = '';

        $rules = [
            'email' => ['required', 'string', 'email:rfc', 'regex:/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/'],
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) { // Validation fails
            // $message = $validator->errors();
            $message = $validator->errors()->first();
        } else {
            try {
                $User = User::select('id', 'email', 'first_name')->where('email', $request->email)->first();
                if ($User) {
                    // Check if token exists then delete first
                    DB::table('password_reset_tokens')->where('email', $request->email)->delete();

                    $token = Str::random(64);
                    $hashedToken = hash('sha256', $token);
                    DB::table('password_reset_tokens')->insert([
                        'email' => $request->email,
                        'token' => $hashedToken,
                        'created_at' => Carbon::now()
                    ]);
                    $maildata = [
                        'username' => $User->first_name,
                        'token' => $token,
                        'url' => route('password.reset', [$token, $request->email])
                    ];

                    Mail::to($request->email)->send(new ResetPasswordEmail($maildata));
                }

                $success = true;
                $message = 'If that email address is in our database, we will send you a password reset link shortly.';
            } catch (\Exception $e) {
                $message = checkResponse($e);
            }
        }
        return response()->json(['success' => $success, 'message' => $message, 'data' => $data, 'redirect' => $redirect]);
    }

    public function ResetPasswordForm(Request $request, $arg1, $arg2 = null, $arg3 = null)
    {
        if ($arg3 !== null) {
            $token = $arg2;
            $email = $arg3;
        } else {
            $token = $arg1;
            $email = $arg2;
        }

        $hashedToken = hash('sha256', $token);
        $data = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->where(function ($q) use ($token, $hashedToken) {
                $q->where('token', $hashedToken)
                  ->orWhere('token', $token);
            })
            ->first();

        if ($data) {
            $to = Carbon::parse($data->created_at);
            $from = Carbon::now();
            $diffInMinutes = $to->diffInMinutes($from);
            if ($diffInMinutes <= $this->forgotPasswordTimeLimite) {
                return view('front.auth.resetPassword', compact('token', 'email'));
            }
        }
        exit('Invalid Token');
    }

    public function ResetPassword(Request $request, ?string $business_slug = null)
    {
        $success = false;
        $message = 'Something Wrong!';
        $data = array();
        $redirect = Route('home');

        $rules = [
            'password' => 'required|min:6',
            'confirm_password' => 'required|min:6|same:password',
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) { // Validation fails
            $message = $validator->errors();
            // $message = $validator->errors()->first();
        } else {
            try {
                DB::beginTransaction();
                $hashedToken = hash('sha256', $request->token);
                $data = DB::table('password_reset_tokens')
                    ->where('email', $request->email)
                    ->where(function ($q) use ($request, $hashedToken) {
                        $q->where('token', $hashedToken)
                          ->orWhere('token', $request->token);
                    })
                    ->lockForUpdate()
                    ->first();

                if ($data) {
                    $User = User::where('email', $request->email)->first();
                    $to = Carbon::parse($data->created_at);
                    $from = Carbon::now();
                    $diffInMinutes = $to->diffInMinutes($from);
                    if ($diffInMinutes <= $this->forgotPasswordTimeLimite) {
                        $User = User::select('id', 'email', 'password')->where('email', $request->email)->lockForUpdate()->first();
                        if ($User) {
                            $User->password = Hash::make($request->password);
                            $User->save();

                            // Invalidate the token after use
                            DB::table('password_reset_tokens')->where('email', $request->email)->delete();

                            $success = true;
                            $message =  'Password reset successfully.';
                            DB::commit();
                        } else {
                            $message = 'Invalid Token';
                            DB::rollBack();
                        }
                    } else {
                        $message = 'Token expired, please try again.';
                        DB::rollBack();
                    }
                } else {
                    $message = 'Invalid Token';
                    DB::rollBack();
                }
            } catch (\Exception $e) {
                DB::rollBack();
                $message = checkResponse($e);
            }
        }
        return response()->json(['success' => $success, 'message' => $message, 'data' => $data, 'redirect' => $redirect]);
    }

    public function destroy(Request $request, ?string $business_slug = null): RedirectResponse|JsonResponse
    {
        if (Auth::check()) {
            User::where('id', Auth::user()->id)->update(['notification_token' => null]);
        }

        $businessSlug = $business_slug ?: $request->route('business_slug');

        // Capture previous URL / Referer before clearing session
        $previousUrl = $request->headers->get('referer') ?: url()->previous();
        if ($previousUrl && !str_starts_with($previousUrl, 'http://') && !str_starts_with($previousUrl, 'https://')) {
            $previousUrl = url($previousUrl);
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $targetUrl = null;

        if ($previousUrl && filter_var($previousUrl, FILTER_VALIDATE_URL)) {
            $parsed = parse_url($previousUrl);
            $path = trim($parsed['path'] ?? '', '/');

            // Do not stay on auth-only pages or logout endpoints after logout
            $isRestricted = str_starts_with($path, 'account')
                || str_starts_with($path, 'verify-contact')
                || str_ends_with($path, 'logout');

            if (!$isRestricted && $path !== '') {
                $targetUrl = $previousUrl;
            }
        }

        if (!$targetUrl) {
            if (!empty($businessSlug)) {
                $targetUrl = route('business-details', ['business_slug' => $businessSlug]);
            } else {
                $targetUrl = route('home');
            }
        }

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['success' => true, 'redirect' => $targetUrl]);
        }

        return redirect()->to($targetUrl);
    }

    public function registerBusinessView(): View
    {
        $VendorPolicy = Cache::rememberForever('VendorPolicy', function () {
            return LegalPage::where('page_type', 'VendorPolicy')->first();
        });
        $businessCat = getBusinessCategory();
        return view('front.auth.businessRegistration', compact('businessCat', 'VendorPolicy'));
    }

    /**
     * Send WhatsApp OTP for user contact verification.
     */
    public function sendUserContactOtp(SendWhatsAppOtpRequest $request, WhatsAppOtpService $otpService): JsonResponse
    {
        $result = $otpService->generateAndSendOtp(
            $request->getContact(),
            $request->input('template_name'),
            $request->input('language'),
            'whatsapp',
            'user'
        );

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'cooldown' => $result['cooldown'] ?? 0,
        ], $result['success'] ? 200 : 422);
    }

    /**
     * Verify WhatsApp OTP for user contact.
     */
    public function verifyUserContactOtp(VerifyWhatsAppOtpRequest $request, WhatsAppOtpService $otpService): JsonResponse
    {
        $result = $otpService->verifyOtp($request->getContact(), $request->otp, 'whatsapp', 'user');

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'token' => $result['token'] ?? null,
        ], $result['success'] ? 200 : 422);
    }

    /**
     * Send WhatsApp OTP for business contact verification.
     */
    public function sendBusinessContactOtp(SendWhatsAppOtpRequest $request, WhatsAppOtpService $otpService): JsonResponse
    {
        $result = $otpService->generateAndSendOtp(
            $request->getContact(),
            $request->input('template_name'),
            $request->input('language'),
            'whatsapp',
            'business'
        );

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'cooldown' => $result['cooldown'] ?? 0,
        ], $result['success'] ? 200 : 422);
    }

    /**
     * Verify WhatsApp OTP for business contact.
     */
    public function verifyBusinessContactOtp(VerifyWhatsAppOtpRequest $request, WhatsAppOtpService $otpService): JsonResponse
    {
        $result = $otpService->verifyOtp($request->getContact(), $request->otp, 'whatsapp', 'business');

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'token' => $result['token'] ?? null,
        ], $result['success'] ? 200 : 422);
    }

    public function registerBusiness(Request $request, CreditService $creditService, WhatsAppOtpService $otpService)
    {
        $success = false;
        $message = 'Something Wrong!';
        $redirect = Route('business.dashboard');
        $data = array();

        DB::beginTransaction();

        try {
            $rules = [
                'business_image' => 'required|mimes:jpg,jpeg,png,webp|',
                'business_logo' => 'required|mimes:jpg,jpeg,png,webp|',
                'business_name' => 'required',
                'business_contact' => ['required', 'digits:10', 'regex:/^[6-9]\d{9}$/', 'unique:businesses,contact'],
                'business_category_ids' => 'required_without:business_category_id|array|min:1',
                'business_category_ids.*' => 'exists:business_categories,id',
                'business_category_id' => 'nullable|exists:business_categories,id',
                'business_type' => 'required',
                'address' => 'required',
                'state_id' => 'required|exists:states,id',
                'city_id' => 'required|exists:cities,id',
                'area' => 'required',
                'pincode' => ['required', 'digits:6'],
                'is_private' => 'nullable|in:0,1',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) { // Validation fails
                $message = $validator->errors();
                // $message = $validator->errors()->first();
            } else if (!$otpService->isContactVerified($request->business_contact, $request->input('whatsapp_verification_token'), 'whatsapp', 'business')) {
                $message = [
                    'business_contact' => ['Please verify your contact number via WhatsApp OTP before completing registration.']
                ];
            } else if ($request->latitude == null || $request->longitude == null) {
                $message = 'Pleaase select location on map';
            } else {

                if (!Auth::check()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Please login first to register a business.',
                        'redirect' => route('login')
                    ], 401);
                }
                $user_id = Auth::id();

                $city = City::where('id', $request->city_id)->first('name');

                $insert = new Business();

                $image_name = fileUploadStorage($request->file('business_image'), 'business_images', 1000, 600);
                $insert->business_image = $image_name;

                $logo_name = fileUploadStorage($request->file('business_logo'), 'business_logos', 500, 130);
                $insert->business_logo = $logo_name;

                $categoryIds = (array) $request->input('business_category_ids', []);
                if (empty($categoryIds) && $request->filled('business_category_id')) {
                    $categoryIds = [$request->input('business_category_id')];
                }
                $primaryCategoryId = !empty($categoryIds) ? $categoryIds[0] : $request->business_category_id;

                $insert->owner_id = $user_id;
                $insert->name = $request->business_name;
                $insert->contact = $request->business_contact;
                $insert->is_contact_verify = 1;
                $insert->slug = generateUniqueSlug(Business::class, $request->business_name . ' ' . $city->name);
                $insert->business_category_id = $primaryCategoryId;
                $insert->business_type = $request->business_type;
                $insert->address = $request->address;
                $insert->latitude = $request->latitude;
                $insert->longitude = $request->longitude;
                $insert->state_id = $request->state_id;
                $insert->city_id = $request->city_id;
                $insert->area = $request->area;

                $insert->pincode = $request->pincode;
                $insert->status = 'active';

                $insert->save();

                if (!empty($categoryIds)) {
                    $insert->businessCategories()->sync($categoryIds);
                }

                updateBusinessSeo($insert->id);

                $business_category = BusinessCategory::select('deduct_credit_per_self_appointment', 'deduct_credit_per_customer_appointment')->find($primaryCategoryId);
                $siteSetting = \App\Models\SiteSetting::first();
                $freeCredit = (float)($siteSetting->free_credit ?? 30);

                // assign appoinment system to business
                BusinessSetting::create([
                    'business_id' => $insert->id,
                    'is_appointment_system' => $request->business_type == 'Appointment' ? true : false,
                    'is_ecommerce_system' => $request->business_type == 'Product' ? true : false,
                    'is_service_system' => $request->business_type == 'Service' ? true : false,
                    'is_private' => $request->input('is_private', 0) == '1' ? true : false,
                    'credit' => 0,
                    'deduct_credit_per_self_appointment' => $business_category->deduct_credit_per_self_appointment ?? 1,
                    'deduct_credit_per_customer_appointment' => $business_category->deduct_credit_per_customer_appointment ?? 1,
                ]);

                if ($freeCredit > 0) {
                    $creditService->addCredit(
                        $insert->id,
                        $freeCredit,
                        'registration',
                        'Welcome registration free credits',
                        $insert->id
                    );
                }

                // add business and expert timing
                $start = '08:00'; // 8 AM
                $end = '20:00';   // 8 PM
                foreach (config('const.week_day_name') as $day) {
                    // Add for business
                    $businessTime = new BusinessTiming();
                    $businessTime->business_id = $insert->id;
                    $businessTime->day = $day;
                    $businessTime->start_time = $start;
                    $businessTime->end_time = $end;
                    $businessTime->save();
                }

                //change user role to seller
                $user = User::select('id', 'role', 'business_id')->find($insert->owner_id);
                if ($user && ($user->role != 'Business' || $user->business_id == null)) {
                    $user->role = 'Business';
                }
                $user->business_id =  $insert->id;
                $user->save();

                if ($user) {
                    $user->getBusinessDetails = Business::select('id', 'owner_id', 'name', 'business_image')->find($insert->id);
                }
                Auth::logout();
                Auth::login($user);
                $user->syncBusinessSessionData($insert->id);

                $success = true;
                $message = 'Business register successfully.';

                DB::commit();
                $otpService->consumeVerification($request->business_contact, 'whatsapp', 'business');


            }
        } catch (\Exception $e) {
            $message = checkResponse($e);
            if (isset($image_name) && !empty($image_name)) {
                fileRemoveStorage($image_name);
            }
            DB::rollBack();
        }
        return response()->json(['success' => $success, 'message' => $message, 'data' => $data, 'redirect' => $redirect]);
    }




    public function redirectToGoogle(Request $request)
    {
        $fcmToken = $request->fcm_token ?? $request->notification_token ?? $request->notificationtoken ?? '';
        $deviceId = $request->device_id ?? '';
        $deviceName = $request->device_name ?? '';
        $platform = $request->platform ?? 'web';

        session()->put('googleAuth', [
            'fcm_token' => $fcmToken,
            'device_id' => $deviceId,
            'device_name' => $deviceName,
            'platform' => $platform,
            'data' => $fcmToken,
            'redirectUrl' => url()->previous(),
            'expires_at' => now()->addMinutes(15),
        ]);
        return Socialite::driver('google')->redirect();
    }

    public function handleGoogleCallback()
    {
        try {
            $session = session('googleAuth');
            $notificationtoken = '';
            $deviceId = null;
            $deviceName = null;
            $platform = 'web';
            $redirectUrl = '/';

            if ($session) {
                $notificationtoken = $session['fcm_token'] ?? ($session['data'] ?? '');
                $deviceId = $session['device_id'] ?? null;
                $deviceName = $session['device_name'] ?? null;
                $platform = $session['platform'] ?? 'web';
                if (!empty($session['redirectUrl'])) {
                    $redirectUrl = $session['redirectUrl'];
                }
            }

            /** @var \Laravel\Socialite\Two\AbstractProvider $driver */
            $driver = Socialite::driver('google');
            $googleUser = $driver->stateless()->user();
            // Check if the user already exists
            $user = User::where('email', $googleUser->getEmail())->first();

            DB::beginTransaction();
            if ($user) {
                // Update user's Google ID if not set
                if (!$user->google_id) {
                    $user->update([
                        'google_key' => $googleUser->getId(),
                    ]);
                }
                if ($user->role == 2 && $user->business_id == null) {
                    $business = Business::select('id', 'owner_id')->where('owner_id', $user->id)->first();
                    $user->business_id = $business->id;
                }
                if (!empty($notificationtoken)) {
                    $user->notification_token = $notificationtoken;
                    $user->fcm_token = $notificationtoken;
                }
                $user->save();
            } else {
                $name = explode(' ', $googleUser->getName());
                // Create a new user
                $user = new User();
                if ($googleUser->getAvatar() != null) {
                    $imageUrl = $googleUser->getAvatar();

                    // Generate a clean image name (or use your own naming logic)
                    $imageName = Str::random(10) . '.png';

                    // Define the path inside the 'public' disk
                    $path = 'user_images/' . $imageName;

                    // Get the image content from the URL
                    $imageContents = file_get_contents($imageUrl);

                    // Store the image in storage/app/public/product-images
                    Storage::disk('public')->put($path, $imageContents);

                    $user->profile =  $path;
                }

                $user->first_name = $name[0];
                $user->last_name = isset($name[1]) != null ? $name[1] : $name[0];
                $user->email = $googleUser->getEmail();
                $user->google_key = $googleUser->getId();
                if (!empty($notificationtoken)) {
                    $user->notification_token = $notificationtoken;
                    $user->fcm_token = $notificationtoken;
                }

                $user->password = Hash::make(Str::random(8)); // Generate a random 8-character password
                $user->save();
            }

            // Sync UserDevice record if notification token is present
            if (!empty($notificationtoken)) {
                $resolvedDeviceId = !empty($deviceId) ? $deviceId : md5(request()->userAgent() ?? 'web');
                $resolvedDeviceName = !empty($deviceName) ? $deviceName : substr(request()->userAgent() ?? 'Browser', 0, 50);

                UserDevice::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'device_id' => $resolvedDeviceId,
                    ],
                    [
                        'fcm_token' => $notificationtoken,
                        'platform' => $platform,
                        'device_name' => $resolvedDeviceName,
                        'last_seen_at' => now(),
                        'is_active' => true,
                    ]
                );
            }

            DB::commit();

            // Log the user in
            $user->load('getBusinessDetails:id,owner_id,name,business_image');
            Auth::login($user);
            request()->session()->regenerate();

            // Enforce single device/browser login per user
            app(\App\Services\SessionLogoutService::class)->logoutOtherDevices($user->id);

            if (isset($redirectUrl) && !empty($redirectUrl)) {
                $targetHost = parse_url($redirectUrl, PHP_URL_HOST);
                if (empty($targetHost) || $targetHost === request()->getHost()) {
                    // Check if logging in from Expert portal
                    if (str_contains($redirectUrl, 'expert-manager') || str_contains($redirectUrl, 'expert/login')) {
                        $expert = \App\Models\Expert::where('user_id', $user->id)->where('status', 'active')->first();
                        if ($expert) {
                            Auth::guard('expert')->login($expert);
                            return redirect()->route('expert.dashboard');
                        }
                    }

                    // Check if logging in from POS portal
                    if (str_contains($redirectUrl, 'pos/login') || str_contains($redirectUrl, 'pos')) {
                        if (in_array($user->role, ['Business', 'User']) && $user->status === 'active') {
                            Auth::guard('pos')->login($user);
                            app(\App\Services\PosSessionService::class)->syncAll($user);
                            return redirect()->route('pos.dashboard');
                        }
                    }

                    // Check if logging in from Business manager portal
                    if (str_contains($redirectUrl, 'business/login') || str_contains($redirectUrl, 'business-login')) {
                        if ($user->role == "Business" || $user->role == 2) {
                            return redirect()->route('business.dashboard');
                        }
                    }

                    return redirect($redirectUrl);
                }
            }
            return redirect()->intended('/');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect('/')->with('error', checkResponse($e, 'Failed to login with Google.'));
        }
    }
}
