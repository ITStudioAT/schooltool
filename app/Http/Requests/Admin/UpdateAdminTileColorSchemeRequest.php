<?php

namespace App\Http\Requests\Admin;

use App\Enums\AdminTileColorScheme;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAdminTileColorSchemeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAdminShellAccess() ?? false;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'admin_tile_color_scheme' => ['required', 'string', Rule::enum(AdminTileColorScheme::class)],
        ];
    }
}
