<?php

namespace App\Http\Resources\Admin\Materials;

use App\Models\MaterialCardAttachment;
use App\Models\TeachingCurriculum;
use App\Support\SafeExternalUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MaterialCardAttachmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $curriculum = $request->route('curriculum');
        $fileRouteParameters = $this->attachment_type === MaterialCardAttachment::TYPE_FILE && $curriculum instanceof TeachingCurriculum
            ? ['curriculum' => $curriculum->id, 'material_card_attachment' => $this->id]
            : null;

        return [
            'id' => $this->id,
            'material_card_id' => $this->material_card_id,
            'attachment_type' => $this->attachment_type,
            'name' => $this->name,
            'url' => SafeExternalUrl::sanitize($this->url),
            'source_url' => SafeExternalUrl::sanitize($this->source_url),
            'file_path' => $this->file_path,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'downloaded_at' => $this->downloaded_at?->toDateTimeString(),
            'preview_url' => $fileRouteParameters === null
                ? null
                : route('admin.teaching.curricula.materials.attachments.preview', $fileRouteParameters, absolute: false),
            'download_url' => $fileRouteParameters === null
                ? null
                : route('admin.teaching.curricula.materials.attachments.download', $fileRouteParameters, absolute: false),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
