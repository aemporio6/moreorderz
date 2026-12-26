<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** Login user. Table t_users (old tool) with new hashed password and role. The old plain `pass` column is never read. */
class User extends Authenticatable
{
    protected $table = 't_users';
    public $timestamps = false;
    protected $guarded = [];
    protected $hidden = ['pass', 'password_hash', 'remember_token', 'totp_secret'];

    /** the main job, while this request works in another job (CompanyJobs); never saved */
    public ?array $jobMain = null;

    public const ROLES = ['OWNER', 'MANAGER', 'PARTNER', 'FINANCE', 'ACCOUNTANT', 'SOURCING', 'WAREHOUSE', 'TL', 'VA'];

    public function getAuthPassword(): string
    {
        return (string) $this->password_hash;
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    /**
     * Owner 18-12: on the PRACTICE copy the roles and permissions are off – whoever signs in there works as the Owner, so a colleague who tries the tool out
     * is never stopped by a permission. Only read this way; the person's real role stays in the database and is what the real tool uses.
     */
    public function getRoleCodeAttribute($v)
    {
        return config('app.practice') && config('app.practice_open') ? 'OWNER' : $v;
    }

    public function isOwner(): bool
    {
        return $this->role_code === 'OWNER';
    }
}
