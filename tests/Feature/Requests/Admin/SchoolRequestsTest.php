<?php

/**
 * Admin School Form Request Tests
 *
 * Tests for school management requests.
 */

use App\Http\Requests\Admin\SchoolAddAdminRequest;
use App\Http\Requests\Admin\SchoolAddLicenceRequest;
use App\Http\Requests\Admin\SchoolDeleteAdminRequest;
use App\Http\Requests\Admin\SchoolDeleteLicenceRequest;
use App\Http\Requests\Admin\SchoolDeleteSchoolsRequest;
use App\Http\Requests\Admin\SchoolIndexRequest;
use App\Http\Requests\Admin\SchoolLoadSchoolLicencesRequest;
use App\Http\Requests\Admin\SchoolStoreRequest;
use App\Http\Requests\Admin\SchoolSwitchSchoolRequest;
use App\Http\Requests\Admin\SchoolUpdateRequest;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->school = School::factory()->create([
        'long_name' => 'Test School',
        'short_name' => 'TS',
        'email' => 'school@example.com',
    ]);
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
});

function validateSchoolRequest(string $requestClass, array $data): Illuminate\Validation\Validator
{
    $request = new $requestClass;

    return Validator::make($data, $request->rules());
}

// ============================================================================
// SchoolIndexRequest
// ============================================================================

describe('SchoolIndexRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolIndexRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes authenticated users', function () {
        Auth::shouldReceive('check')->andReturn(true);
        $request = new SchoolIndexRequest;
        expect($request->authorize())->toBeTrue();
    });
});

// ============================================================================
// SchoolStoreRequest
// ============================================================================

describe('SchoolStoreRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolStoreRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes super admins', function () {
        $this->actingAs($this->user->assignRole(Role::findOrCreate('super_admin', 'web')), 'web');
        $request = new SchoolStoreRequest;
        expect($request->authorize())->toBeTrue();
    });

    it('passes with valid data', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => 'New School Name',
            'short_name' => 'NSN',
            'email' => 'newschool@example.com',
            'upload_file' => null,
            'color' => '#336699',
            'is_selectable' => true,
        ]);

        expect($validator->passes())->toBeTrue();
    });

    it('rejects an invalid color', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => 'New School Name',
            'short_name' => 'NSN',
            'email' => 'newschool@example.com',
            'color' => 'red',
            'is_selectable' => true,
        ]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('color'))->toBeTrue();
    });

    it('fails when long_name is missing', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'short_name' => 'NSN',
            'email' => 'newschool@example.com',
        ]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('long_name'))->toBeTrue();
    });

    it('fails when short_name is missing', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => 'New School',
            'email' => 'newschool@example.com',
        ]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('short_name'))->toBeTrue();
    });

    it('fails when email is missing', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => 'New School',
            'short_name' => 'NSN',
        ]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('email'))->toBeTrue();
    });

    it('fails when email is invalid', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => 'New School',
            'short_name' => 'NSN',
            'email' => 'not-an-email',
        ]);

        expect($validator->fails())->toBeTrue();
    });

    it('fails when long_name exceeds max length', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => str_repeat('a', 256),
            'short_name' => 'NSN',
            'email' => 'new@example.com',
        ]);

        expect($validator->fails())->toBeTrue();
    });

    it('fails when long_name is not unique', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => 'Test School', // Already exists
            'short_name' => 'NSN',
            'email' => 'new@example.com',
        ]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('long_name'))->toBeTrue();
    });

    it('fails when email is not unique', function () {
        $validator = validateSchoolRequest(SchoolStoreRequest::class, [
            'long_name' => 'New School',
            'short_name' => 'NSN',
            'email' => 'school@example.com', // Already exists
        ]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('email'))->toBeTrue();
    });
});

// ============================================================================
// SchoolUpdateRequest
// ============================================================================

describe('SchoolUpdateRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolUpdateRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes authenticated users', function () {
        Auth::shouldReceive('check')->andReturn(true);
        $request = new SchoolUpdateRequest;
        expect($request->authorize())->toBeTrue();
    });
});

// ============================================================================
// SchoolSwitchSchoolRequest
// ============================================================================

describe('SchoolSwitchSchoolRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolSwitchSchoolRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes authenticated users', function () {
        Auth::shouldReceive('check')->andReturn(true);
        $request = new SchoolSwitchSchoolRequest;
        expect($request->authorize())->toBeTrue();
    });

    it('passes with valid school_id', function () {
        $validator = validateSchoolRequest(SchoolSwitchSchoolRequest::class, [
            'school_id' => $this->school->id,
        ]);

        expect($validator->passes())->toBeTrue();
    });

    it('fails when school_id is missing', function () {
        $validator = validateSchoolRequest(SchoolSwitchSchoolRequest::class, []);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('school_id'))->toBeTrue();
    });

    it('fails when school_id does not exist', function () {
        $validator = validateSchoolRequest(SchoolSwitchSchoolRequest::class, [
            'school_id' => 99999,
        ]);

        expect($validator->fails())->toBeTrue();
    });
});

// ============================================================================
// SchoolLoadSchoolLicencesRequest
// ============================================================================

describe('SchoolLoadSchoolLicencesRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolLoadSchoolLicencesRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes authenticated users', function () {
        Auth::shouldReceive('check')->andReturn(true);
        $request = new SchoolLoadSchoolLicencesRequest;
        expect($request->authorize())->toBeTrue();
    });

    it('passes with valid school_id', function () {
        $validator = validateSchoolRequest(SchoolLoadSchoolLicencesRequest::class, [
            'school_id' => $this->school->id,
        ]);

        expect($validator->passes())->toBeTrue();
    });

    it('fails when school_id is missing', function () {
        $validator = validateSchoolRequest(SchoolLoadSchoolLicencesRequest::class, []);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has('school_id'))->toBeTrue();
    });
});

// ============================================================================
// SchoolAddLicenceRequest
// ============================================================================

describe('SchoolAddLicenceRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolAddLicenceRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes authenticated users', function () {
        Auth::shouldReceive('check')->andReturn(true);
        $request = new SchoolAddLicenceRequest;
        expect($request->authorize())->toBeTrue();
    });
});

// ============================================================================
// SchoolDeleteLicenceRequest
// ============================================================================

describe('SchoolDeleteLicenceRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolDeleteLicenceRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes authenticated users', function () {
        Auth::shouldReceive('check')->andReturn(true);
        $request = new SchoolDeleteLicenceRequest;
        expect($request->authorize())->toBeTrue();
    });
});

// ============================================================================
// SchoolAddAdminRequest
// ============================================================================

describe('SchoolAddAdminRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolAddAdminRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes super admins', function () {
        $this->actingAs($this->user->assignRole(Role::findOrCreate('super_admin', 'web')), 'web');
        $request = new SchoolAddAdminRequest;
        expect($request->authorize())->toBeTrue();
    });
});

// ============================================================================
// SchoolDeleteAdminRequest
// ============================================================================

describe('SchoolDeleteAdminRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolDeleteAdminRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes super admins', function () {
        $this->actingAs($this->user->assignRole(Role::findOrCreate('super_admin', 'web')), 'web');
        $request = new SchoolDeleteAdminRequest;
        expect($request->authorize())->toBeTrue();
    });
});

// ============================================================================
// SchoolDeleteSchoolsRequest
// ============================================================================

describe('SchoolDeleteSchoolsRequest', function () {
    it('requires authentication', function () {
        $request = new SchoolDeleteSchoolsRequest;
        expect($request->authorize())->toBeFalse();
    });

    it('authorizes super admins', function () {
        $this->actingAs($this->user->assignRole(Role::findOrCreate('super_admin', 'web')), 'web');
        $request = new SchoolDeleteSchoolsRequest;
        expect($request->authorize())->toBeTrue();
    });

    it('accepts a lifecycle action, exact school IDs and signed preview', function () {
        $validator = validateSchoolRequest(SchoolDeleteSchoolsRequest::class, [
            'action' => 'archive',
            'ids' => [$this->school->id],
            'preview' => str_repeat('a', 64),
        ]);

        expect($validator->passes())->toBeTrue();
    });

    it('requires a valid signature and unique IDs to apply a school lifecycle action', function () {
        $validator = validateSchoolRequest(SchoolDeleteSchoolsRequest::class, [
            'action' => 'archive',
            'ids' => [$this->school->id, $this->school->id],
            'preview' => 'unsigned',
        ]);

        expect($validator->fails())->toBeTrue();
        expect($validator->errors()->keys())->toContain('ids.0', 'ids.1', 'preview');
    });
});
