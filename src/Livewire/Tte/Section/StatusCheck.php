<?php

namespace Nawasara\AsnPortal\Livewire\Tte\Section;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Nawasara\AsnPortal\Services\Tte\EsignClient;
use Nawasara\AsnPortal\Services\Tte\TteChecker;
use Nawasara\AsnPortal\Services\Tte\TteUsage;
use Nawasara\AsnPortal\Support\Tte\TteIdentity;
use Spatie\Activitylog\Models\Activity;

/**
 * TTE account status of ANY person by NIK or email, for the help desk
 * (FR-38, D-24). Every check is audited (activity log `asn-portal-tte`:
 * actor, time, masked identity, result); a check whose audit row cannot be
 * written is not shown. The identity typed is cleared after each check and
 * never logged in full.
 */
class StatusCheck extends Component
{
    public const LOG_NAME = 'asn-portal-tte';

    public const EVENT = 'tte_status_checked';

    /** Per admin; generous for a help desk, small enough to stop a sweep. */
    public const PER_HOUR = 30;

    public string $identity = '';

    /** @var array{status: string, masked_identity: string, kind: string, message: ?string, valid_until: ?string}|null */
    #[Locked]
    public ?array $result = null;

    #[Locked]
    public ?string $failure = null;

    /** Every request, not only the first render. */
    public function boot(): void
    {
        $this->authorize('asn-portal.tte.check');
    }

    public function check(): void
    {
        $this->result = null;
        $this->failure = null;

        $value = trim($this->identity);
        $digits = preg_replace('/[\s.-]/', '', $value) ?? '';
        if (TteIdentity::validNik($digits)) {
            [$kind, $value] = [TteIdentity::NIK, $digits];
        } elseif (($email = TteIdentity::normalizeEmail($value)) !== null) {
            [$kind, $value] = [TteIdentity::EMAIL, $email];
        } else {
            $this->addError('identity', 'Isi NIK 16 angka atau alamat email.');

            return;
        }

        $userId = Auth::id();
        if (! RateLimiter::attempt('tte-admin-status:'.$userId, self::PER_HOUR, fn () => true, 3600)) {
            $this->addError('identity', 'Terlalu banyak cek dalam satu jam. Coba lagi nanti.');

            return;
        }

        $this->identity = '';
        $masked = TteIdentity::mask($kind, $value);
        $answer = app(TteChecker::class)->status($kind, $value, TteUsage::SOURCE_ADMIN);
        $status = $answer['outcome'] === 'ok' ? $answer['status'] : 'unavailable';

        // FR-37b: by NIK, BSrE's profile also gives the certificate end date.
        $validUntil = null;
        if ($kind === TteIdentity::NIK && $answer['outcome'] === 'ok') {
            $profile = app(EsignClient::class)->profile($value);
            $validUntil = $profile['outcome'] === 'ok' ? $profile['profile']['valid_until'] : null;
        }

        try {
            activity(self::LOG_NAME)
                ->causedBy(Auth::user())
                ->event(self::EVENT)
                ->withProperties(['identity_kind' => $kind, 'masked_identity' => $masked, 'result' => $status])
                ->log('Cek status akun TTE');
        } catch (\Throwable $e) {
            Log::error('tte.admin status audit failed', ['error' => $e::class, 'user_id' => $userId]);
            $this->failure = 'Audit tidak dapat dicatat, jadi hasil tidak ditampilkan. Coba lagi.';

            return;
        }

        Log::info('tte.admin status checked', ['user_id' => $userId, 'identity_kind' => $kind, 'result' => $status]);
        unset($this->recent);

        if ($answer['outcome'] !== 'ok') {
            $this->failure = 'Layanan TTE BSrE sedang tidak dapat dihubungi. Coba lagi nanti.';

            return;
        }

        $this->result = ['status' => $status, 'masked_identity' => $masked, 'kind' => $kind, 'message' => $answer['message'], 'valid_until' => $validUntil];
    }

    /**
     * The latest audited checks (masked), newest first.
     *
     * @return list<array{at: string, actor: string, masked_identity: string, result: string}>
     */
    #[Computed]
    public function recent(): array
    {
        return Activity::query()
            ->with('causer')
            ->where('log_name', self::LOG_NAME)
            ->where('event', self::EVENT)
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (Activity $a) => [
                'at' => $a->created_at->timezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y H:i'),
                'actor' => (string) ($a->causer?->name ?? '-'),
                'masked_identity' => (string) $a->getExtraProperty('masked_identity'),
                'result' => (string) $a->getExtraProperty('result'),
            ])
            ->all();
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.tte.section.status-check');
    }
}
