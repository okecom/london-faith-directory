<?php

namespace App\Services;

use App\Models\Group;
use App\Models\OrganisationRequest;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ApproveOrganisationRequest
{
    public function approve(
        int $requestId,
        User $reviewer,
        int $adminUserId,
        ?string $reviewNotes = null
    ): Organization {
        if (
            $reviewer->role !== User::ROLE_SITE_ADMIN ||
            ! $reviewer->is_active
        ) {
            throw ValidationException::withMessages([
                'reviewer' => 'Only active site administrators can approve requests.',
            ]);
        }

        return DB::transaction(function () use (
            $requestId,
            $reviewer,
            $adminUserId,
            $reviewNotes
        ) {
            $request = OrganisationRequest::query()
                ->lockForUpdate()
                ->findOrFail($requestId);

            if ($request->status !== 'pending') {
                throw ValidationException::withMessages([
                    'request' => 'This request has already been reviewed.',
                ]);
            }

            $admin = User::query()
                ->whereKey($adminUserId)
                ->where('role', User::ROLE_REGISTERED_USER)
                ->where('is_active', true)
                ->first();

            if (! $admin) {
                throw ValidationException::withMessages([
                    'admin_user_id' => 'Select an active registered user.',
                ]);
            }

            // Validate the request's data before creating records.
            $data = Validator::make($request->getAttributes(), [
                'organisation_name' => 'required|string|max:255',
                'denomination_id' => 'required|exists:denominations,id',
                'description' => 'nullable|string',
                'city' => 'required|string|max:255',
                'address_line' => 'required|string',
                'postcode' => 'required|string|max:20',
                'contact_name' => 'required|string|max:255',
                'contact_email' => 'required|email|max:255',
                'contact_phone' => 'required|string|max:30',
            ])->validate();

            $address = implode(', ', [
                trim($data['address_line']),
                trim($data['city']),
                trim($data['postcode']),
                trim($request->country ?: 'United Kingdom'),
            ]);

            if (mb_strlen($address) > 255) {
                throw ValidationException::withMessages([
                    'address' => 'The combined address exceeds 255 characters.',
                ]);
            }

            // Reuse an existing location when possible.
            $city = trim($data['city']);

            $locationId = DB::table('locations')
                ->where('name', $city)
                ->value('id');

            if (! $locationId) {
                $locationId = DB::table('locations')->insertGetId([
                    'name' => $city,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $organization = Organization::create([
                'name' => $data['organisation_name'],
                'denomination_id' => $data['denomination_id'],
                'location_id' => $locationId,
                'description' => $data['description'] ?? null,
                'address' => $address,
                'telephone' => $data['contact_phone'],
                'email' => $data['contact_email'],
                'head' => $data['contact_name'],
            ]);

            $adminGroup = Group::create([
                'organization_id' => $organization->id,
                'name' => 'Organisation Admin',
                'description' => 'Protected organisation administration group.',
                'is_head_office' => false,
                'is_system' => true,
                'system_key' => 'organisation_admin',
                'group_type' => 'administration',
                'visibility' => 'private',
                'status' => 'active',
            ]);

            Group::create([
                'organization_id' => $organization->id,
                'name' => 'Leadership Team',
                'description' => 'Protected organisation leadership group.',
                'is_head_office' => false,
                'is_system' => true,
                'system_key' => 'leadership_team',
                'group_type' => 'leadership',
                'visibility' => 'private',
                'status' => 'active',
            ]);

            $adminGroup->users()->attach($admin->id, [
                'membership_role' => 'group_admin',
                'status' => 'approved',
                'joined_at' => now(),
            ]);

            // Grant organisation management permissions to
            // the existing registered user.
            $admin->role = User::ROLE_ORGANISATION_ADMIN;
            $admin->organization_id = $organization->id;
            $admin->save();

            // Explicit updates avoid requiring approval fields
            // to be mass assignable on OrganisationRequest.
            $request->status = 'approved';
            $request->reviewed_by = $reviewer->id;
            $request->reviewed_at = now();
            $request->review_notes = $reviewNotes;
            $request->assigned_admin_user_id = $admin->id;
            $request->organisation_id = $organization->id;
            $request->save();

            return $organization;
        });
    }
}
