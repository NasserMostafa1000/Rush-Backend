<?php

namespace App\Business\Services;

use App\Business\Auth\FirebaseTokenVerifier;
use App\Business\Exceptions\ApiException;
use App\Business\Support\IdentityFormats;
use App\Business\Support\PhoneNumber;
use App\Data\Models\AccountRecoveryRequest;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverWallet;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Account deletion (soft: the row stays for orders, payments and audits, the
 * phone/email are freed) and recovery of a driver account whose phone is lost.
 */
class AccountService
{
    private const OPEN_ORDER_STATUSES = [
        OrderStatus::PENDING_PAYMENT, OrderStatus::CONFIRMED, OrderStatus::AWAITING_CASH,
        OrderStatus::AWAITING_DRIVER, OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP,
    ];

    public function __construct(
        private readonly FirebaseTokenVerifier $firebase,
        private readonly CloudflareR2Service $r2,
    ) {
    }

    /** What the user loses, and what blocks deletion right now. */
    public function deletionSummary(User $user): array
    {
        $wallet = DriverWallet::query()->where("user_id", $user->id)->first();
        $balance = (float) ($wallet?->balance ?? 0);
        $pending = (float) ($wallet?->pending_payout ?? 0);
        $open = Order::query()
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('driver_id', $user->id))
            ->whereIn('status_id', self::OPEN_ORDER_STATUSES)
            ->count();

        $blockers = [];
        if ($open > 0) {
            $blockers[] = 'open_orders';
        }
        if ($balance < 0) {
            $blockers[] = 'wallet_debt';
        }
        if ($pending > 0) {
            $blockers[] = 'pending_payout';
        }

        return [
            'phone' => $user->phone,
            'loyalty_points' => (int) $user->loyalty_points,
            'wallet_balance' => number_format($balance, 2, '.', ''),
            'pending_payout' => number_format($pending, 2, '.', ''),
            'open_orders' => $open,
            'saved_addresses' => $user->savedAddresses()->count(),
            'saved_cards' => $user->savedCards()->count(),
            'orders' => Order::query()->where('user_id', $user->id)->count(),
            'needs_password' => (bool) $user->password,
            'can_delete' => $blockers === [],
            'blockers' => $blockers,
        ];
    }

    /**
     * Soft-deletes after a fresh SMS code to the account's own phone.
     * Tokens are revoked, the driver goes offline, identifiers are freed.
     */
    public function delete(User $user, ?string $otpToken, ?string $reason, ?string $password = null): void
    {
        // Password when the account has one, otherwise a fresh SMS code to its phone.
        if ($user->password) {
            if ($password === null || ! \Illuminate\Support\Facades\Hash::check($password, $user->password)) {
                throw ApiException::make('password_invalid', app()->getLocale() === 'ar' ? 'كلمة المرور غير صحيحة.' : 'The password is incorrect.', 422);
            }
        } else {
            $this->assertPhoneOtp((string) $user->phone, $otpToken);
        }

        $summary = $this->deletionSummary($user);
        if (! $summary['can_delete']) {
            $first = $summary['blockers'][0];
            $ar = app()->getLocale() === 'ar';
            $msg = match ($first) {
                'open_orders' => $ar ? 'لديك طلبات جارية. أكملها أو ألغِها قبل حذف الحساب.' : 'You have active orders. Finish or cancel them before deleting your account.',
                'wallet_debt' => $ar ? 'عليك مبلغ مستحق للتطبيق. سدّده قبل حذف الحساب.' : 'You owe the app money. Settle your wallet before deleting your account.',
                default => $ar ? 'لديك طلب سحب قيد المعالجة. انتظر حتى يكتمل.' : 'A payout is still being processed. Wait until it completes.',
            };
            throw ApiException::make('account_delete_blocked', $msg, 409, ['blockers' => $summary['blockers']]);
        }

        DB::transaction(function () use ($user, $reason) {
            $user->tokens()->delete();
            \App\Data\Models\UserDeviceToken::query()->where("user_id", $user->id)->delete();
            DriverProfile::query()->where('user_id', $user->id)->update(['is_online' => false]);
            $user->forceFill([
                'deleted_identity' => [
                    'phone' => $user->phone,
                    'email' => $user->email,
                    'google_id' => $user->google_id,
                    'apple_id' => $user->apple_id,
                    'loyalty_points' => (int) $user->loyalty_points,
                ],
                'deletion_reason' => $reason ? mb_substr($reason, 0, 500) : null,
                'phone' => null,
                'email' => null,
                'google_id' => null,
                'apple_id' => null,
            ])->saveQuietly();
            $user->delete();
        });
    }

    /** Ways a driver who lost their phone can prove they own the account. */
    public function recoveryOptions(string $oldPhone): array
    {
        $user = $this->recoverableUser($oldPhone);
        $profile = DriverProfile::query()->where('user_id', $user->id)->first();

        $isDriver = (int) $user->user_role_id === UserRole::DRIVER;

        return [
            'password' => filled($user->password),
            'email' => $user->email ? $this->maskEmail($user->email) : null,
            'emergency_phone' => $isDriver && $profile?->emergency_contact_phone ? $this->maskPhone($profile->emergency_contact_phone) : null,
            'identity' => $isDriver,
            'pending' => AccountRecoveryRequest::query()->where('user_id', $user->id)->where('status', 'pending')->exists(),
        ];
    }

    public function sendRecoveryEmailCode(string $oldPhone): void
    {
        $user = $this->recoverableUser($oldPhone);
        if (! $user->email) {
            throw ApiException::make('recovery_no_email', 'No email on this account.', 422);
        }
        $key = 'recovery:email:'.$user->id;
        if (Cache::has($key.':sent')) {
            throw ApiException::make('recovery_code_wait', 'Wait a minute before asking for another code.', 429);
        }
        $code = (string) random_int(100000, 999999);
        Cache::put($key, ['hash' => hash('sha256', $code), 'tries' => 0], now()->addMinutes(15));
        Cache::put($key.':sent', 1, now()->addMinute());

        Mail::raw(
            "Your Rush account recovery code is {$code}. It expires in 15 minutes.\n\n"
            ."رمز استعادة حسابك في راش هو {$code}. صالح لمدة 15 دقيقة.\n\n"
            .'If you did not ask for this, ignore this email.',
            fn ($m) => $m->to($user->email)->subject('Rush account recovery code')
        );
    }

    /**
     * Files a recovery request. The new phone must be proven with an SMS code;
     * the old account is proven by email code, emergency-phone SMS or ID + selfie.
     */
    public function submitRecovery(array $data, ?UploadedFile $idFront, ?UploadedFile $selfie): AccountRecoveryRequest
    {
        $user = $this->recoverableUser($data['old_phone']);
        if (AccountRecoveryRequest::query()->where('user_id', $user->id)->where('status', 'pending')->exists()) {
            throw ApiException::make('recovery_pending', 'A recovery request for this account is already under review.', 409);
        }

        $newPhone = PhoneNumber::uae($data['new_phone']);
        if ($newPhone === PhoneNumber::uae((string) $user->phone)) {
            throw ApiException::make('recovery_same_phone', 'The new number must be different from the old one.', 422);
        }
        $this->assertPhoneOtp($newPhone, $data['new_phone_token'] ?? null);
        if (User::query()->where('phone', $newPhone)->exists()) {
            throw ApiException::make('recovery_phone_taken', 'The new number already belongs to another account.', 409);
        }

        $method = $data['method'];
        $verified = false;
        $paths = ['id_front_path' => null, 'selfie_path' => null];
        if ($method === 'password') {
            $this->assertRecoveryPassword($user, $data['password'] ?? null);
            $verified = true;
        } elseif ($method === 'email') {
            $this->assertEmailCode($user, $data['email_code'] ?? null);
            $verified = true;
        } elseif ($method === 'emergency_phone') {
            $profile = DriverProfile::query()->where('user_id', $user->id)->first();
            $emergency = $profile?->emergency_contact_phone ? PhoneNumber::uae($profile->emergency_contact_phone) : null;
            if (! $emergency) {
                throw ApiException::make('recovery_no_emergency', 'No emergency phone on this account.', 422);
            }
            $this->assertPhoneOtp($emergency, $data['emergency_token'] ?? null);
            $verified = true;
        } else {
            if (! $user->email && blank($data['contact_email'] ?? null)) {
                throw ApiException::make('recovery_email_required', app()->getLocale() === 'ar' ? 'أدخل بريدًا إلكترونيًا لنرسل لك قرار المراجعة.' : 'Enter an email so we can send you the review decision.', 422);
            }
            if ((int) $user->user_role_id !== UserRole::DRIVER) {
                throw ApiException::make('recovery_method_unavailable', 'This verification method is not available for this account.', 422);
            }
            if (! $idFront || ! $selfie) {
                throw ApiException::make('recovery_files_required', 'Emirates ID photo and a live selfie are required.', 422);
            }
            if (! IdentityFormats::isEmiratesId((string) ($data['emirates_id'] ?? ''))) {
                throw ApiException::make('emirates_id_invalid', __('validation.emirates_id'), 422);
            }
            $paths['id_front_path'] = $this->r2->upload($idFront, 'recovery/id');
            $paths['selfie_path'] = $this->r2->upload($selfie, 'recovery/selfie');
        }

        $req = AccountRecoveryRequest::query()->create([
            'user_id' => $user->id,
            'method' => $method,
            'old_phone' => (string) $user->phone,
            'new_phone' => $newPhone,
            'contact_email' => $data['contact_email'] ?? $user->email,
            'emirates_id' => $method === 'identity' ? IdentityFormats::formatEmiratesId((string) $data['emirates_id']) : null,
            'id_front_path' => $paths['id_front_path'],
            'selfie_path' => $paths['selfie_path'],
            'evidence_verified' => $verified,
            'status' => 'pending',
            'status_token_hash' => hash('sha256', $statusToken = Str::random(40)),
        ]);

        if ($verified && in_array($method, AccountRecoveryRequest::INSTANT_METHODS, true)) {
            $this->applyRecovery($req, null, null);
            $this->mailDecision($req->fresh(), true);
        }

        $fresh = $req->fresh();
        $fresh->setAttribute('plain_status_token', $statusToken);

        return $fresh;
    }

    /** Status of one request, for the app that filed it (proven by its secret). */
    public function recoveryStatus(int $id, string $token): array
    {
        $req = AccountRecoveryRequest::query()->find($id);
        if (! $req || ! $req->status_token_hash || ! hash_equals($req->status_token_hash, hash('sha256', $token))) {
            throw ApiException::make('recovery_not_found', 'Recovery request not found.', 404);
        }

        return [
            'id' => $req->id,
            'status' => $req->status,
            'method' => $req->method,
            'new_phone' => $req->new_phone,
            'admin_note' => $req->status === 'rejected' ? $req->admin_note : null,
            'created_at' => $req->created_at?->toIso8601String(),
            'reviewed_at' => $req->reviewed_at?->toIso8601String(),
        ];
    }

    public function approveRecovery(AccountRecoveryRequest $req, User $admin, ?string $note): void
    {
        $this->applyRecovery($req, $admin, $note);
        $this->mailDecision($req->fresh(), true);
    }

    /** Moves the account to the new number and signs out every old session. */
    private function applyRecovery(AccountRecoveryRequest $req, ?User $admin, ?string $note): void
    {
        DB::transaction(function () use ($req, $admin, $note) {
            $req->refresh();
            if ($req->status !== 'pending') {
                throw ApiException::make('recovery_closed', 'This request was already reviewed.', 409);
            }
            if (User::query()->where('phone', $req->new_phone)->exists()) {
                throw ApiException::make('recovery_phone_taken', 'The new number now belongs to another account.', 409);
            }
            $user = User::query()->findOrFail($req->user_id);
            $user->tokens()->delete();
            \App\Data\Models\UserDeviceToken::query()->where('user_id', $user->id)->delete();
            $user->forceFill(['phone' => $req->new_phone, 'phone_verified_at' => now()])->save();
            $req->forceFill(['status' => 'approved', 'admin_note' => $note, 'reviewed_by' => $admin?->id, 'reviewed_at' => now()])->save();
        });
    }

    public function rejectRecovery(AccountRecoveryRequest $req, User $admin, string $note): void
    {
        if ($req->status !== 'pending') {
            throw ApiException::make('recovery_closed', 'This request was already reviewed.', 409);
        }
        $req->forceFill(['status' => 'rejected', 'admin_note' => $note, 'reviewed_by' => $admin->id, 'reviewed_at' => now()])->save();
        $this->mailDecision($req, false);
    }

    private function mailDecision(AccountRecoveryRequest $req, bool $approved): void
    {
        if (! $req->contact_email) {
            return;
        }
        $body = $approved
            ? "Your Rush account has been moved to the number {$req->new_phone}. Sign in with that number.\n\n"
              ."تم نقل حسابك في راش إلى الرقم {$req->new_phone}. سجّل الدخول بهذا الرقم."
            : "Your Rush account recovery request was not approved.\nReason: {$req->admin_note}\n\n"
              ."لم تتم الموافقة على طلب استعادة حسابك في راش.\nالسبب: {$req->admin_note}";
        try {
            Mail::raw($body, fn ($m) => $m->to($req->contact_email)
                ->subject($approved ? 'Rush account recovered' : 'Rush account recovery request'));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function recoverableUser(string $oldPhone): User
    {
        $user = User::query()->where('phone', PhoneNumber::uae($oldPhone))
            ->where('user_role_id', '!=', UserRole::ADMIN)->first();
        if (! $user) {
            throw ApiException::make('account_not_found', 'No account found for this number.', 404);
        }

        return $user;
    }

    private function assertPhoneOtp(string $phone, ?string $token): void
    {
        if (! config('rush.auth.phone_otp_required')) {
            return;
        }
        if ($token === null || $token === '') {
            throw ApiException::make('otp_required', 'A verification code is required.', 422);
        }
        $demo = config('rush.auth.phone_otp_demo');
        if ($demo && hash_equals((string) $demo, $token)) {
            return;
        }
        if (! hash_equals(PhoneNumber::uae($phone), PhoneNumber::uae($this->firebase->verifiedPhone($token)))) {
            throw ApiException::make('otp_invalid', 'Phone verification failed. Request a new code.', 401);
        }
    }

    /** Password proof with a 5-tries / 15-minute lock per account. */
    private function assertRecoveryPassword(User $user, ?string $password): void
    {
        $key = 'recovery:password:'.$user->id;
        $tries = (int) Cache::get($key, 0);
        if ($tries >= 5) {
            throw ApiException::make('recovery_locked', 'Too many wrong attempts. Try again in 15 minutes.', 429);
        }
        if (! filled($user->password) || $password === null || ! Hash::check($password, $user->password)) {
            Cache::put($key, $tries + 1, now()->addMinutes(15));
            throw ApiException::make('recovery_password_invalid', 'The password is not correct.', 422);
        }
        Cache::forget($key);
    }

    private function assertEmailCode(User $user, ?string $code): void
    {
        $key = 'recovery:email:'.$user->id;
        $entry = Cache::get($key);
        if (! is_array($entry) || $code === null || $entry['tries'] >= 5) {
            throw ApiException::make('recovery_code_invalid', 'The email code is invalid or expired.', 422);
        }
        if (! hash_equals($entry['hash'], hash('sha256', trim($code)))) {
            $entry['tries']++;
            Cache::put($key, $entry, now()->addMinutes(15));
            throw ApiException::make('recovery_code_invalid', 'The email code is invalid or expired.', 422);
        }
        Cache::forget($key);
    }

    private function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2).str_repeat('•', max(2, mb_strlen($name) - 2)).'@'.$domain;
    }

    private function maskPhone(string $phone): string
    {
        $d = PhoneNumber::uae($phone);

        return '+'.substr($d, 0, 3).' •• ••• '.substr($d, -4);
    }
}
