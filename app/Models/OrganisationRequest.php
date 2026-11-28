<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganisationRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'requested_by',
        'organisation_name',
        'denomination_id',
        'description',
        'country',
        'city',
        'address_line',
        'postcode',
        'contact_name',
        'contact_email',
        'contact_phone',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function denomination(): BelongsTo
    {
        return $this->belongsTo(Denomination::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'assigned_admin_user_id'
        );
    }

   public function organisation(): BelongsTo
    {
        return $this->belongsTo(
            Organization::class,
            'organisation_id'
        );
    }
}
