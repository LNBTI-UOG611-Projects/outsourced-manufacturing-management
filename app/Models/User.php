<?php

namespace App\Models;

use App\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property string $user_id
 * @property string $name
 * @property string $email
 * @property UserRole|null $role
 * @property string $account_status
 * @property string $password_hash
 * @property string|null $profile_pic
 * @property Carbon|null $password_set_at
 * @property Carbon|null $email_verified_at
 * @property string|null $remember_token
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 */
#[Fillable(['name', 'email', 'password_hash'])]
#[Hidden(['password_hash', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable, TwoFactorAuthenticatable;

    protected $table = 'iomdms.system_users';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    public function supportedRole(): ?UserRole
    {
        $role = $this->getAttributes()['role'] ?? null;

        return is_string($role) ? UserRole::tryFrom($role) : null;
    }

    public function sessionFingerprint(): string
    {
        $deactivations = DB::table('iomdms.audit_logs')
            ->where('entity_type', 'system_users')
            ->where('entity_id', $this->user_id)
            ->where('action', 'account.deactivated')
            ->count();

        return hash('sha256', $this->user_id.':'.$this->password_hash.':'.$deactivations);
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function twoFactorChallengeFingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->sessionFingerprint(),
            $this->two_factor_secret,
            $this->two_factor_confirmed_at?->format('c'),
            $this->two_factor_recovery_codes,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'email_verified_at' => 'datetime',
            'password_set_at' => 'datetime',
            'password_hash' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
