<?php

namespace App\Http\Resources\Admin;

use App\Enums\AdminTileColorScheme;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserWithRoleResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'short' => $this->short,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'use_school_color_for_admin_ui' => (bool) $this->use_school_color_for_admin_ui,
            'admin_tile_color_scheme' => ($this->admin_tile_color_scheme ?? AdminTileColorScheme::Light)->value,
            'admin_tile_animations_enabled' => $this->admin_tile_animations_enabled ?? true,
            'is_2fa' => $this->is_2fa ? true : false,
            'is_active' => $this->is_active ? true : false,
            'is_confirmed' => $this->confirmed_at ? true : false,
            'confirmed_at' => Carbon::parse($this->confirmed_at)->format('d.m.Y'),
            'is_verified' => $this->email_verified_at ? true : false,
            'email_verified_at' => Carbon::parse($this->email_verified_at)->format('d.m.Y'),
            'login_at' => $this->login_at ? Carbon::parse($this->login_at)->format('d.m.Y  H:i') : null,
            'login_ip' => $this->login_ip ? $this->login_ip : null,
            'teaching_active_semester' => $this->teaching_active_semester,
            'teaching_curricula_enabled' => $this->teaching_curricula_enabled ?? true,
            'teaching_calculations_enabled' => data_get($this->teaching_grade_columns_by_schoolyear, 'calculations_enabled', true) !== false,
            'teaching_show_attendance' => $this->teaching_show_attendance ?? true,
            'teaching_show_works' => $this->teaching_show_works ?? true,
            'teaching_show_games' => $this->teaching_show_games ?? true,
            'teaching_show_evening_school' => (bool) $this->teaching_show_evening_school,
            'teaching_count_for_semester_2_date' => $this->teaching_count_for_semester_2_date,
            'roles' => $this->roles->sortBy('name')->pluck('name')->values(),
        ];
    }
}
