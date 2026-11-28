
<?php

use App\Models\Denomination;
use App\Models\Group;
use App\Models\OrganisationRequest;
use App\Models\Organization;
use App\Models\Religion;
use App\Models\User;
use App\Services\ApproveOrganisationRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {

    // Safety check: never run these tests on the main database.
    expect(DB::connection()->getDatabaseName())
        ->toBe('london_faith_directory_testing');

    DB::beginTransaction();

    $this->requester = User::factory()->create([
        'role' => User::ROLE_REGISTERED_USER,
        'organization_id' => null,
        'is_active' => true,
        'must_change_password' => false,
    ]);

    $this->siteAdmin = User::factory()->create([
        'role' => User::ROLE_SITE_ADMIN,
        'organization_id' => null,
        'is_active' => true,
        'must_change_password' => false,
    ]);

    $this->assignedAdmin = User::factory()->create([
        'role' => User::ROLE_REGISTERED_USER,
        'organization_id' => null,
        'is_active' => true,
        'must_change_password' => false,
    ]);

    $this->religion = Religion::create([
        'name' => 'Approval Test Religion ' . uniqid(),
    ]);

    $this->denomination = Denomination::create([
        'religion_id' => $this->religion->id,
        'name' => 'Approval Test Denomination ' . uniqid(),
    ]);

    $this->organisationRequest = OrganisationRequest::create([
        'requested_by' => $this->requester->id,
        'organisation_name' => 'Approval Test Organisation ' . uniqid(),
        'denomination_id' => $this->denomination->id,
        'description' => 'Organisation approval test.',
        'country' => 'United Kingdom',
        'city' => 'London',
        'address_line' => '10 Test Street',
        'postcode' => 'SW1A 1AA',
        'contact_name' => 'Test Contact',
        'contact_email' => 'contact@example.com',
        'contact_phone' => '02079460000',
    ])->refresh();
});

afterEach(function () {
    if (
        DB::connection()->getDatabaseName()
            === 'london_faith_directory_testing'
        && DB::transactionLevel() > 0
    ) {
        DB::rollBack();
    }
});

test('active site administrator can approve a pending organisation request', function () {

    expect($this->organisationRequest->status)
        ->toBe('pending');

    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id,
            'Organisation verified and approved.'
        );

    expect($organization)
        ->toBeInstanceOf(Organization::class);

    $this->assertDatabaseHas('organizations', [
        'id' => $organization->id,
        'name' => $this->organisationRequest->organisation_name,
        'denomination_id' => $this->denomination->id,
        'address' => '10 Test Street, London, SW1A 1AA, United Kingdom',
    ]);

    $this->assertDatabaseHas('groups', [
        'organization_id' => $organization->id,
        'name' => 'Organisation Admin',
        'is_system' => true,
        'system_key' => 'organisation_admin',
        'group_type' => 'administration',
        'visibility' => 'private',
        'status' => 'active',
    ]);

    $this->assertDatabaseHas('groups', [
        'organization_id' => $organization->id,
        'name' => 'Leadership Team',
        'is_system' => true,
        'system_key' => 'leadership_team',
        'group_type' => 'leadership',
        'visibility' => 'private',
        'status' => 'active',
    ]);

    $adminGroup = Group::query()
        ->where('organization_id', $organization->id)
        ->where('system_key', 'organisation_admin')
        ->firstOrFail();

    $this->assertDatabaseHas('group_members', [
        'group_id' => $adminGroup->id,
        'user_id' => $this->assignedAdmin->id,
        'membership_role' => 'group_admin',
        'status' => 'approved',
    ]);

    $this->assertDatabaseMissing('group_members', [
        'group_id' => $adminGroup->id,
        'user_id' => $this->requester->id,
    ]);

    $this->assertDatabaseHas('organisation_requests', [
        'id' => $this->organisationRequest->id,
        'status' => 'approved',
        'reviewed_by' => $this->siteAdmin->id,
        'assigned_admin_user_id' => $this->assignedAdmin->id,
        'organisation_id' => $organization->id,
        'review_notes' => 'Organisation verified and approved.',
    ]);

    $this->organisationRequest->refresh();

    expect($this->organisationRequest->reviewed_at)
        ->not->toBeNull();

    expect($this->organisationRequest->organisation->id)
        ->toBe($organization->id);
});


test('registered user cannot approve an organisation request', function () {

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->requester,
            $this->assignedAdmin->id
        ))
        ->toThrow(ValidationException::class);

    expect($this->organisationRequest->fresh()->status)
        ->toBe('pending');

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);
});


test('organisation administrator cannot approve an organisation request', function () {

    $organizationAdmin = User::factory()->create([
        'role' => User::ROLE_ORGANISATION_ADMIN,
        'organization_id' => null,
        'is_active' => true,
        'must_change_password' => false,
    ]);

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $organizationAdmin,
            $this->assignedAdmin->id
        ))
        ->toThrow(ValidationException::class);

    expect($this->organisationRequest->fresh()->status)
        ->toBe('pending');

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);
});


test('inactive site administrator cannot approve an organisation request', function () {

    $this->siteAdmin->is_active = false;
    $this->siteAdmin->save();

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        ))
        ->toThrow(ValidationException::class);

    expect($this->organisationRequest->fresh()->status)
        ->toBe('pending');

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);
});


test('inactive registered user cannot be appointed organisation administrator', function () {

    $this->assignedAdmin->is_active = false;
    $this->assignedAdmin->save();

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        ))
        ->toThrow(ValidationException::class);

    expect($this->organisationRequest->fresh()->status)
        ->toBe('pending');

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);
});


test('non-existent user cannot be appointed organisation administrator', function () {

    $nonExistentUserId = User::max('id') + 1;

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $nonExistentUserId
        ))
        ->toThrow(ValidationException::class);

    expect($this->organisationRequest->fresh()->status)
        ->toBe('pending');

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);
});
