<?php

namespace App\Support;

use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\Request;

final class SchoolyearDeletion
{
    public static function confirmationContext(Request $request, User $actor): array
    {
        self::authorize($actor);
        $input = $request->validate([
            'target_id' => ['prohibited'],
            'context' => ['required', 'array:school_id,ids,preview'],
            'context.school_id' => ['required', 'integer', 'min:1'],
            'context.ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'context.ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'context.preview' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
        ])['context'];

        return self::context($actor, $input);
    }

    public static function authorize(User $actor): void
    {
        abort_unless($actor->school_id && $actor->hasRole('admin') && ! $actor->isExplicitlyInactive(), 403);
    }

    public static function rules(bool $requiresPreview, bool $isBatch = true): array
    {
        return [
            'school_id' => ['required', 'integer', 'min:1'],
            'ids' => $isBatch ? ['required', 'array', 'list', 'min:1', 'max:100'] : ['prohibited'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'preview' => $requiresPreview ? ['required', 'regex:/\A[a-f0-9]{64}\z/'] : ['prohibited'],
        ];
    }

    public static function context(User $actor, array $input): array
    {
        $schoolId = (int) $input['school_id'];
        abort_unless((int) $actor->school_id === $schoolId, 404);

        return ['school_id' => $schoolId] + UserService::accountSelection($input['ids'])
            + (isset($input['preview']) ? ['preview' => $input['preview']] : []);
    }
}
