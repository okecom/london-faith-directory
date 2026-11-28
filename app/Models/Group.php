<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;


class Group extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'organization_id',
        'name',
        'description',
        'contact_name',
        'telephone',
        'email',
        'is_head_office',
        'is_system',
        'system_key',
        'group_type',
        'visibility',
        'status',
    ];

    protected $casts = [
        'is_head_office' => 'boolean',
        'is_system' => 'boolean',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

   

    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'group_members')
            ->withPivot([
                'membership_role',
                'status',
                'joined_at',
            ])
            ->withTimestamps();
    }

}