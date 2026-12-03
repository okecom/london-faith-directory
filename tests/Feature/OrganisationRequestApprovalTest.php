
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use App\Models\Event as EventModel;
use App\Models\EventType;
use App\Models\Location;
use App\Models\Media;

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


test('an approved organisation request cannot be approved twice', function () {

    $service = app(ApproveOrganisationRequest::class);

    $organization = $service->approve(
        $this->organisationRequest->id,
        $this->siteAdmin,
        $this->assignedAdmin->id
    );

    expect(fn () => $service->approve(
        $this->organisationRequest->id,
        $this->siteAdmin,
        $this->assignedAdmin->id
    ))->toThrow(
        ValidationException::class,
        'This request has already been reviewed.'
    );

    expect(
        Organization::where(
            'name',
            $this->organisationRequest->organisation_name
        )->count()
    )->toBe(1);

    expect(
        Group::where('organization_id', $organization->id)
            ->where('is_system', true)
            ->count()
    )->toBe(2);

    $this->assertDatabaseHas('organisation_requests', [
        'id' => $this->organisationRequest->id,
        'status' => 'approved',
        'organisation_id' => $organization->id,
    ]);
});


test('a rejected organisation request cannot be approved', function () {

    $this->organisationRequest->status = 'rejected';
    $this->organisationRequest->reviewed_by = $this->siteAdmin->id;
    $this->organisationRequest->reviewed_at = now();
    $this->organisationRequest->review_notes = 'Request rejected.';
    $this->organisationRequest->save();

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        ))
        ->toThrow(
            ValidationException::class,
            'This request has already been reviewed.'
        );

    $this->assertDatabaseHas('organisation_requests', [
        'id' => $this->organisationRequest->id,
        'status' => 'rejected',
        'organisation_id' => null,
        'assigned_admin_user_id' => null,
        'review_notes' => 'Request rejected.',
    ]);

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);
});


test('a site administrator cannot be appointed organisation administrator', function () {

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->siteAdmin->id
        ))
        ->toThrow(
            ValidationException::class,
            'Select an active registered user.'
        );

    expect($this->organisationRequest->fresh()->status)
        ->toBe('pending');

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);
});


test('an existing organisation administrator cannot be appointed through approval', function () {

    $existingLocationId = DB::table('locations')->insertGetId([
        'name' => 'Existing Test Location ' . uniqid(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $existingOrganization = Organization::create([
        'name' => 'Existing Test Organisation ' . uniqid(),
        'denomination_id' => $this->denomination->id,
        'location_id' => $existingLocationId,
        'address' => '20 Test Street',
    ]);

    $existingAdmin = User::factory()->create([
        'role' => User::ROLE_ORGANISATION_ADMIN,
        'organization_id' => $existingOrganization->id,
        'is_active' => true,
        'must_change_password' => false,
    ]);

    expect(fn () => app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $existingAdmin->id
        ))
        ->toThrow(
            ValidationException::class,
            'Select an active registered user.'
        );

    expect($this->organisationRequest->fresh()->status)
        ->toBe('pending');

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);

    $this->assertDatabaseHas('users', [
        'id' => $existingAdmin->id,
        'role' => User::ROLE_ORGANISATION_ADMIN,
        'organization_id' => $existingOrganization->id,
    ]);
});


test('failed approval rolls back all organisation creation changes', function () {

    $city = 'Rollback Test City ' . uniqid();

    $this->organisationRequest->city = $city;
    $this->organisationRequest->save();

    $organizationCount = DB::table('organizations')->count();
    $groupCount = DB::table('groups')->count();
    $membershipCount = DB::table('group_members')->count();
    $locationCount = DB::table('locations')->count();

    // Temporarily isolate model event listeners.
    $originalDispatcher = Group::getEventDispatcher();

    Group::setEventDispatcher(clone $originalDispatcher);

    $failureTriggered = false;

    Group::creating(function (Group $group) use (&$failureTriggered) {

        if ($group->system_key === 'leadership_team') {
            $failureTriggered = true;

            throw new \RuntimeException(
                'Simulated Leadership Team creation failure.'
            );
        }
    });

    try {
        expect(fn () => app(ApproveOrganisationRequest::class)
            ->approve(
                $this->organisationRequest->id,
                $this->siteAdmin,
                $this->assignedAdmin->id
            ))
            ->toThrow(
                \RuntimeException::class,
                'Simulated Leadership Team creation failure.'
            );
    } finally {
        Group::setEventDispatcher($originalDispatcher);
    }

    expect($failureTriggered)->toBeTrue();

    expect(DB::table('organizations')->count())
        ->toBe($organizationCount);

    expect(DB::table('groups')->count())
        ->toBe($groupCount);

    expect(DB::table('group_members')->count())
        ->toBe($membershipCount);

    expect(DB::table('locations')->count())
        ->toBe($locationCount);

    $this->assertDatabaseMissing('organizations', [
        'name' => $this->organisationRequest->organisation_name,
    ]);

    $this->assertDatabaseMissing('locations', [
        'name' => $city,
    ]);

    $this->assertDatabaseHas('organisation_requests', [
        'id' => $this->organisationRequest->id,
        'status' => 'pending',
        'organisation_id' => null,
        'assigned_admin_user_id' => null,
        'reviewed_by' => null,
        'reviewed_at' => null,
    ]);
});


test('database prevents duplicate system groups within an organisation', function () {

    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $duplicateRejected = false;

    try {
        DB::table('groups')->insert([
            'organization_id' => $organization->id,
            'name' => 'Duplicate Organisation Admin',
            'description' => 'Duplicate system group test.',
            'is_head_office' => false,
            'is_system' => true,
            'system_key' => 'organisation_admin',
            'group_type' => 'administration',
            'visibility' => 'private',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } catch (QueryException $exception) {

        // MySQL error 1062 indicates a duplicate unique key.
        expect((int) ($exception->errorInfo[1] ?? 0))
            ->toBe(1062);

        expect($exception->getMessage())
            ->toContain(
                'groups_organization_system_key_unique'
            );

        $duplicateRejected = true;
    }

    expect($duplicateRejected)->toBeTrue();

    expect(
        Group::where('organization_id', $organization->id)
            ->where('system_key', 'organisation_admin')
            ->count()
    )->toBe(1);

    expect(
        Group::where('organization_id', $organization->id)
            ->where('is_system', true)
            ->count()
    )->toBe(2);
});


test('appointed organisation administrator can access their organisation management page', function () {

    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $appointedAdmin = $this->assignedAdmin->fresh();

    $this->actingAs($appointedAdmin)
        ->get(route('organizations.manage.edit', $organization))
        ->assertOk();

    expect($appointedAdmin->role)
        ->toBe(User::ROLE_ORGANISATION_ADMIN);

    expect((int) $appointedAdmin->organization_id)
        ->toBe((int) $organization->id);

    expect($appointedAdmin->is_active)
        ->toBeTrue();

    $adminGroup = Group::where(
        'organization_id',
        $organization->id
    )
        ->where('system_key', 'organisation_admin')
        ->firstOrFail();

    $this->assertDatabaseHas('group_members', [
        'group_id' => $adminGroup->id,
        'user_id' => $appointedAdmin->id,
        'membership_role' => 'group_admin',
        'status' => 'approved',
    ]);
});


test('protected system groups cannot be archived', function (
    string $administrator,
    string $systemKey
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $group = Group::where(
        'organization_id',
        $organization->id
    )
        ->where('system_key', $systemKey)
        ->firstOrFail();

    $user = $administrator === 'site_admin'
        ? $this->siteAdmin
        : $this->assignedAdmin->fresh();

    expect($group->is_system)->toBeTrue();

    $this->actingAs($user)
        ->delete(route('groups.manage.destroy', $group))
        ->assertForbidden();

    $this->assertDatabaseHas('groups', [
        'id' => $group->id,
        'organization_id' => $organization->id,
        'is_system' => true,
        'system_key' => $systemKey,
        'status' => 'active',
        'deleted_at' => null,
    ]);

})->with([
    'OA14a organisation admin archives admin group' => [
        'organisation_admin',
        'organisation_admin',
    ],
    'OA14b organisation admin archives leadership group' => [
        'organisation_admin',
        'leadership_team',
    ],
    'OA14c site admin archives admin group' => [
        'site_admin',
        'organisation_admin',
    ],
    'OA14d site admin archives leadership group' => [
        'site_admin',
        'leadership_team',
    ],
]);

test('ordinary groups can still be archived', function (
    string $administrator
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $group = Group::create([
        'organization_id' => $organization->id,
        'name' => 'Ordinary Test Group',
        'description' => 'Ordinary group archive test.',
        'is_head_office' => false,
        'is_system' => false,
        'group_type' => 'general',
        'visibility' => 'public',
        'status' => 'active',
    ]);

    $user = $administrator === 'site_admin'
        ? $this->siteAdmin
        : $this->assignedAdmin->fresh();

    $this->actingAs($user)
        ->delete(route('groups.manage.destroy', $group))
        ->assertRedirect(
            route('groups.manage.index', [
                'organization_id' => $organization->id,
            ])
        );

    $this->assertSoftDeleted('groups', [
        'id' => $group->id,
    ]);

})->with([
    'OA14e organisation administrator' => [
        'organisation_admin',
    ],
    'OA14f site administrator' => [
        'site_admin',
    ],
]);


test('appointed administrator cannot manage another organisation', function (
    string $scenario
) {
    // Approve Organisation A and appoint its administrator.
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $appointedAdmin = $this->assignedAdmin->fresh();

    expect($appointedAdmin->role)
        ->toBe(User::ROLE_ORGANISATION_ADMIN);

    expect((int) $appointedAdmin->organization_id)
        ->toBe((int) $organization->id);

    // Create an independent Organisation B.
    $location = Location::create([
        'name' => 'OA15 Test Location ' . uniqid(),
    ]);

    $otherOrganization = Organization::create([
        'name' => 'OA15 Other Organisation ' . uniqid(),
        'denomination_id' => $this->denomination->id,
        'location_id' => $location->id,
        'description' => 'Independent organisation.',
        'address' => '20 Other Test Street',
    ]);

    // Create an ordinary group belonging to Organisation B.
    $otherGroup = Group::create([
        'organization_id' => $otherOrganization->id,
        'name' => 'OA15 Other Group',
        'description' => 'Independent organisation group.',
        'is_head_office' => false,
        'is_system' => false,
        'group_type' => 'general',
        'visibility' => 'public',
        'status' => 'active',
    ]);

    // Create an event belonging to Organisation B.
    $eventType = EventType::create([
        'name' => 'OA15 Event Type ' . uniqid(),
    ]);

    $otherEvent = EventModel::create([
        'group_id' => $otherGroup->id,
        'event_type_id' => $eventType->id,
        'location_id' => $location->id,
        'name' => 'OA15 Other Event',
        'description' => 'Independent organisation event.',
        'start_datetime' => now()->addDay(),
    ]);

    // Create media belonging to Organisation B.
    $otherMedia = Media::create([
        'group_id' => $otherGroup->id,
        'title' => 'OA15 Other Media',
        'description' => 'Independent organisation media.',
        'type' => 'link',
        'external_url' => 'https://example.com/oa15',
        'access_level' => Media::ACCESS_PUBLIC,
    ]);

    $this->actingAs($appointedAdmin);

    // Attempt an unauthorised management operation.
    $response = match ($scenario) {

        'organisation_edit' => $this->get(
            route(
                'organizations.manage.edit',
                $otherOrganization
            )
        ),

        'organisation_update' => $this->put(
            route(
                'organizations.manage.update',
                $otherOrganization
            ),
            [
                'name' => 'Tampered Organisation',
            ]
        ),

        'group_view' => $this->get(
            route(
                'groups.manage.show',
                $otherGroup
            )
        ),

        'group_update' => $this->put(
            route(
                'groups.manage.update',
                $otherGroup
            ),
            [
                'name' => 'Tampered Group',
            ]
        ),

        'group_archive' => $this->delete(
            route(
                'groups.manage.destroy',
                $otherGroup
            )
        ),

        'group_create' => $this->get(
            route(
                'groups.manage.create',
                $otherOrganization
            )
        ),

        'event_view' => $this->get(
            route(
                'events.manage.show',
                $otherEvent
            )
        ),

        'event_archive' => $this->delete(
            route(
                'events.manage.destroy',
                $otherEvent
            )
        ),

        'media_view' => $this->get(
            route(
                'media.manage.show',
                $otherMedia
            )
        ),

        'media_archive' => $this->delete(
            route(
                'media.manage.destroy',
                $otherMedia
            )
        ),
    };

    $response->assertForbidden();

    // Verify that Organisation B remains unchanged.
    $this->assertDatabaseHas('organizations', [
        'id' => $otherOrganization->id,
        'name' => $otherOrganization->name,
        'deleted_at' => null,
    ]);

    $this->assertDatabaseHas('groups', [
        'id' => $otherGroup->id,
        'organization_id' => $otherOrganization->id,
        'name' => 'OA15 Other Group',
        'deleted_at' => null,
    ]);

    $this->assertDatabaseHas('events', [
        'id' => $otherEvent->id,
        'group_id' => $otherGroup->id,
        'name' => 'OA15 Other Event',
        'deleted_at' => null,
    ]);

    $this->assertDatabaseHas('media', [
        'id' => $otherMedia->id,
        'group_id' => $otherGroup->id,
        'title' => 'OA15 Other Media',
        'deleted_at' => null,
    ]);

})->with([
    'OA15a edit another organisation' => [
        'organisation_edit',
    ],
    'OA15b update another organisation' => [
        'organisation_update',
    ],
    'OA15c view another organisations group' => [
        'group_view',
    ],
    'OA15d update another organisations group' => [
        'group_update',
    ],
    'OA15e archive another organisations group' => [
        'group_archive',
    ],
    'OA15f create group for another organisation' => [
        'group_create',
    ],
    'OA15g view another organisations event' => [
        'event_view',
    ],
    'OA15h archive another organisations event' => [
        'event_archive',
    ],
    'OA15i view another organisations media' => [
        'media_view',
    ],
    'OA15j archive another organisations media' => [
        'media_archive',
    ],
]);


test('management access respects administrator account activation', function (
    string $administrator,
    bool $isActive
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $user = $administrator === 'site_admin'
        ? $this->siteAdmin->fresh()
        : $this->assignedAdmin->fresh();

    $user->is_active = $isActive;
    $user->save();

    $response = $this->actingAs($user->fresh())
        ->get(route('organizations.manage.edit', $organization));

    if ($isActive) {
        $response->assertOk();

        $this->assertAuthenticatedAs($user);
    } else {
        $response->assertRedirect(route('login'));

        $response->assertSessionHasErrors([
            'email' => 'Your account has been deactivated.',
        ]);

        $this->assertGuest();
    }

})->with([
    'OA16a active organisation administrator' => [
        'organisation_admin', true,
    ],
    'OA16b inactive organisation administrator' => [
        'organisation_admin', false,
    ],
    'OA16c active site administrator' => [
        'site_admin', true,
    ],
    'OA16d inactive site administrator' => [
        'site_admin', false,
    ],
]);


test('administrator deactivated during an authenticated session loses management access', function (
    string $administrator
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $user = $administrator === 'site_admin'
        ? $this->siteAdmin->fresh()
        : $this->assignedAdmin->fresh();

    $managementUrl = route(
        'organizations.manage.edit',
        $organization
    );

    // Establish a session-based authenticated login.
    $sessionKey = auth()->guard('web')->getName();

    $this->withSession([
        $sessionKey => $user->id,
    ])->get($managementUrl)
        ->assertOk();

    $this->assertAuthenticatedAs($user);

    // Simulate deactivation by a separate administrator.
    User::whereKey($user->id)->update([
        'is_active' => false,
    ]);

    expect($user->fresh()->is_active)->toBeFalse();

    // Clear the cached authenticated user so the guard
    // reloads the account from the database.
    auth()->guard('web')->forgetUser();

    // Attempt another request using the existing session.
    $this->get($managementUrl)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors([
            'email' => 'Your account has been deactivated.',
        ]);

    $this->assertGuest();

    // Verify that deactivation remains recorded.
    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'is_active' => false,
    ]);

})->with([
    'OA16e organisation administrator deactivated during session' => [
        'organisation_admin',
    ],
    'OA16f site administrator deactivated during session' => [
        'site_admin',
    ],
]);



test('OA16g reactivated organisation administrator can regain management access', function () {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $user = $this->assignedAdmin->fresh();

    $user->is_active = false;
    $user->save();

    expect($user->fresh()->is_active)->toBeFalse();

    $user->is_active = true;
    $user->save();

    expect($user->fresh()->is_active)->toBeTrue();

    $this->actingAs($user->fresh())
        ->get(route('organizations.manage.edit', $organization))
        ->assertOk();

    $this->assertAuthenticatedAs($user);
});



test('OA16h registered user remains excluded from management access', function () {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $this->actingAs($this->requester->fresh())
        ->get(route('organizations.manage.edit', $organization))
        ->assertForbidden();

    $this->assertAuthenticatedAs($this->requester);
});


test('protected system group attributes cannot be manipulated', function (
    string $administrator,
    string $systemKey,
    string $scenario
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $group = Group::where(
        'organization_id',
        $organization->id
    )->where(
        'system_key',
        $systemKey
    )->firstOrFail();

    // Create a valid alternative organisation so that
    // ownership manipulation uses a real database ID.
    $otherOrganization = Organization::create([
        'name' => 'OA17 Other Organisation ' . uniqid(),
        'denomination_id' => $organization->denomination_id,
        'location_id' => $organization->location_id,
        'description' => 'Independent test organisation.',
        'address' => '20 Other Test Street',
    ]);

    $user = $administrator === 'site_admin'
        ? $this->siteAdmin->fresh()
        : $this->assignedAdmin->fresh();

    $originalAttributes = [
        'organization_id' => $group->organization_id,
        'is_system' => true,
        'system_key' => $group->system_key,
        'group_type' => $group->group_type,
        'visibility' => 'private',
        'status' => 'active',
        'is_head_office' => false,
    ];

    $manipulatedAttributes = match ($scenario) {
        'is_system' => [
            'is_system' => false,
        ],
        'system_key' => [
            'system_key' => 'manipulated_key',
        ],
        'group_type' => [
            'group_type' => 'general',
        ],
        'visibility' => [
            'visibility' => 'public',
        ],
        'status' => [
            'status' => 'inactive',
        ],
        'ownership' => [
            'organization_id' => $otherOrganization->id,
        ],
        'head_office' => [
            'is_head_office' => true,
        ],
        'all' => [
            'is_system' => false,
            'system_key' => 'manipulated_key',
            'group_type' => 'general',
            'visibility' => 'public',
            'status' => 'inactive',
            'organization_id' => $otherOrganization->id,
            'is_head_office' => true,
        ],
    };

    $payload = array_merge([
        'name' => $group->name,
        'description' => 'OA17 permitted description update.',
    ], $manipulatedAttributes);

    $this->actingAs($user)
        ->put(
            route('groups.manage.update', $group),
            $payload
        )
        ->assertRedirect(
            route('groups.manage.index', [
                'organization_id' => $organization->id,
            ])
        )
        ->assertSessionHasNoErrors();

    // Verify that every protected attribute is preserved.
    $this->assertDatabaseHas('groups', array_merge([
        'id' => $group->id,
        'name' => $group->name,
        'description' => 'OA17 permitted description update.',
        'deleted_at' => null,
    ], $originalAttributes));

})->with([
    'OA17a remove system protection' => [
        'organisation_admin',
        'organisation_admin',
        'is_system',
    ],
    'OA17b change system key' => [
        'organisation_admin',
        'organisation_admin',
        'system_key',
    ],
    'OA17c change group type' => [
        'organisation_admin',
        'organisation_admin',
        'group_type',
    ],
    'OA17d change group visibility' => [
        'organisation_admin',
        'organisation_admin',
        'visibility',
    ],
    'OA17e change group status' => [
        'organisation_admin',
        'organisation_admin',
        'status',
    ],
    'OA17f transfer group ownership' => [
        'organisation_admin',
        'organisation_admin',
        'ownership',
    ],
    'OA17h site administrator manipulates protected attributes' => [
        'site_admin',
        'organisation_admin',
        'all',
    ],
    'OA17k organisation administrator manipulates leadership team' => [
        'organisation_admin',
        'leadership_team',
        'all',
    ],
    'OA17l site administrator manipulates leadership team' => [
        'site_admin',
        'leadership_team',
        'all',
    ],
    'OA17o assign unauthorised head office status' => [
        'organisation_admin',
        'organisation_admin',
        'head_office',
    ],
]);


test('ordinary group creation cannot assign protected system attributes', function (
    string $administrator
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $otherOrganization = Organization::create([
        'name' => 'OA17 Other Organisation ' . uniqid(),
        'denomination_id' => $organization->denomination_id,
        'location_id' => $organization->location_id,
        'description' => 'Independent test organisation.',
        'address' => '20 Other Test Street',
    ]);

    $user = $administrator === 'site_admin'
        ? $this->siteAdmin->fresh()
        : $this->assignedAdmin->fresh();

    $groupName = 'OA17 Ordinary Group ' . uniqid();

    $this->actingAs($user)
        ->post(
            route('groups.manage.store', $organization),
            [
                'name' => $groupName,
                'description' => 'Ordinary group creation test.',
                'organization_id' => $otherOrganization->id,
                'is_system' => true,
                'system_key' => 'unauthorised_system_group',
                'group_type' => 'administration',
                'visibility' => 'private',
                'status' => 'inactive',
                'is_head_office' => true,
            ]
        )
        ->assertRedirect(
            route('groups.manage.index', [
                'organization_id' => $organization->id,
            ])
        )
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('groups', [
        'organization_id' => $organization->id,
        'name' => $groupName,
        'is_system' => false,
        'system_key' => null,
        'group_type' => 'general',
        'visibility' => 'public',
        'status' => 'active',
        'is_head_office' => false,
        'deleted_at' => null,
    ]);

    $this->assertDatabaseMissing('groups', [
        'organization_id' => $otherOrganization->id,
        'name' => $groupName,
    ]);

    expect(
        Group::where('organization_id', $organization->id)
            ->where('is_system', true)
            ->count()
    )->toBe(2);

})->with([
    'OA17g organisation administrator creates unauthorised system group' => [
        'organisation_admin',
    ],
    'OA17n site administrator creates unauthorised system group' => [
        'site_admin',
    ],
]);


test('system group archive protection cannot be bypassed through attribute manipulation', function (
    string $systemKey
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $group = Group::where(
        'organization_id',
        $organization->id
    )->where(
        'system_key',
        $systemKey
    )->firstOrFail();

    $user = $this->assignedAdmin->fresh();

    $this->actingAs($user)
        ->put(
            route('groups.manage.update', $group),
            [
                'name' => $group->name,
                'description' => $group->description,
                'is_system' => false,
                'system_key' => null,
                'group_type' => 'general',
            ]
        )
        ->assertRedirect(
            route('groups.manage.index', [
                'organization_id' => $organization->id,
            ])
        )
        ->assertSessionHasNoErrors();

    expect($group->fresh()->is_system)->toBeTrue();

    $this->delete(
        route('groups.manage.destroy', $group)
    )->assertForbidden();

    $this->assertDatabaseHas('groups', [
        'id' => $group->id,
        'organization_id' => $organization->id,
        'is_system' => true,
        'system_key' => $systemKey,
        'status' => 'active',
        'deleted_at' => null,
    ]);

})->with([
    'OA17i bypass organisation admin archive protection' => [
        'organisation_admin',
    ],
    'OA17m bypass leadership team archive protection' => [
        'leadership_team',
    ],
]);


test('administrator can update permitted system group information', function (
    string $systemKey
) {
    $organization = app(ApproveOrganisationRequest::class)
        ->approve(
            $this->organisationRequest->id,
            $this->siteAdmin,
            $this->assignedAdmin->id
        );

    $group = Group::where(
        'organization_id',
        $organization->id
    )->where(
        'system_key',
        $systemKey
    )->firstOrFail();

    $user = $this->assignedAdmin->fresh();

    $this->actingAs($user)
        ->put(
            route('groups.manage.update', $group),
            [
                'name' => $group->name,
                'description' => 'Updated protected group description.',
                'contact_name' => 'Updated Contact',
                'telephone' => '02079460001',
                'email' => 'updated@example.com',
            ]
        )
        ->assertRedirect(
            route('groups.manage.index', [
                'organization_id' => $organization->id,
            ])
        )
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('groups', [
        'id' => $group->id,
        'organization_id' => $organization->id,
        'name' => $group->name,
        'description' => 'Updated protected group description.',
        'contact_name' => 'Updated Contact',
        'telephone' => '02079460001',
        'email' => 'updated@example.com',
        'is_system' => true,
        'system_key' => $systemKey,
        'group_type' => $group->group_type,
        'visibility' => 'private',
        'status' => 'active',
        'is_head_office' => false,
        'deleted_at' => null,
    ]);

})->with([
    'OA17j update permitted organisation admin information' => [
        'organisation_admin',
    ],
    'OA17p update permitted leadership team information' => [
        'leadership_team',
    ],
]);

