<?php

namespace App\Models;

use App\Services\EmailVerification;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, MustVerifyEmailTrait, Notifiable;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_OWNER = 'owner';
    public const ROLE_MEMBER = 'member';

    public const SOURCE_SIGNUP = 'signup';
    public const SOURCE_ADMIN = 'admin';
    public const SOURCE_TEAM = 'team';

    // role and source are never mass-assignable: they are set explicitly by the code that creates the account.
    protected $fillable = ['name', 'email', 'password', 'company', 'timezone', 'parent_id', 'permissions'];

    protected $hidden = ['password', 'remember_token', 'verification_code_hash'];

    /** Permission keys a virtual (sub) user can be granted. Owners have all of them. */
    public const PERMISSIONS = [
        'files.manage'      => 'Upload and delete files',
        'playlists.manage'  => 'Create and edit playlists and apps',
        'broadcasts.manage' => 'Create, edit, play and stop broadcasts',
        'devices.view'      => 'View devices',
        'devices.manage'    => 'Activate, edit, remove devices and send commands',
    ];

    /** Type keys shown in the Users module (key => label). */
    public const TYPES = [
        'admin' => 'Administrator',
        'signup' => 'Self-registered',
        'admin_created' => 'Admin-created',
        'team' => 'Team member',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'permissions' => 'array',
            'quota_bytes' => 'integer',
            'disabled_at' => 'datetime',
            'last_login_at' => 'datetime',
            'verification_code_expires_at' => 'datetime',
            'verification_sent_at' => 'datetime',
        ];
    }

    public function isOwner(): bool
    {
        return $this->parent_id === null;
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN && $this->parent_id === null;
    }

    /** Suspended directly, or part of an account whose owner is suspended. */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null || ($this->parent_id !== null && $this->parent?->disabled_at !== null);
    }

    /** One of User::TYPES. */
    public function typeKey(): string
    {
        if ($this->role === self::ROLE_ADMIN) {
            return 'admin';
        }
        if ($this->source === self::SOURCE_TEAM) {
            return 'team';
        }
        if ($this->source === self::SOURCE_ADMIN) {
            return 'admin_created';
        }

        return 'signup';
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->typeKey()];
    }

    public static function adminCount(): int
    {
        return static::query()->where('role', self::ROLE_ADMIN)->whereNull('parent_id')->count();
    }

    /** The id that every data row (files, playlists, devices...) is scoped by. */
    public function accountId(): int
    {
        return $this->parent_id ?? $this->id;
    }

    public function account(): self
    {
        return $this->parent_id ? $this->parent : $this;
    }

    public function parent() { return $this->belongsTo(self::class, 'parent_id'); }

    public function virtualUsers() { return $this->hasMany(self::class, 'parent_id'); }

    /** Owners can do everything; sub-users only what was granted. View-only access is always allowed to browse. */
    public function hasPermission(string $key): bool
    {
        return $this->isOwner() || in_array($key, $this->permissions ?? [], true);
    }

    /** Sends (or re-sends) the verification mail with a fresh code. Returns false if the mail could not be sent. */
    public function sendEmailVerificationNotification(): bool
    {
        return app(EmailVerification::class)->issue($this);
    }
}
