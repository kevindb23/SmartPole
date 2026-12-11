<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'company', 'timezone', 'parent_id', 'permissions'];

    protected $hidden = ['password', 'remember_token'];

    /** Permission keys a virtual (sub) user can be granted. Owners have all of them. */
    public const PERMISSIONS = [
        'files.manage'      => 'Upload and delete files',
        'playlists.manage'  => 'Create and edit playlists and apps',
        'broadcasts.manage' => 'Create, edit, play and stop broadcasts',
        'devices.view'      => 'View devices',
        'devices.manage'    => 'Activate, edit, remove devices and send commands',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'permissions' => 'array',
            'quota_bytes' => 'integer',
        ];
    }

    public function isOwner(): bool
    {
        return $this->parent_id === null;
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
}
