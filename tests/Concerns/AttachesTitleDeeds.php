<?php

namespace Tests\Concerns;

use App\Models\Attachment;
use App\Models\Property;

/** Properties need a title deed on file before they can be submitted for verification or approved. */
trait AttachesTitleDeeds
{
    protected function attachTitleDeed(Property $property): Attachment
    {
        return $property->attachments()->create([
            'collection' => 'title_deed',
            'path' => 'title-deeds/deed-'.$property->id.'.pdf',
            'original_name' => 'deed-'.$property->id.'.pdf',
            'mime' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $property->owner_id,
        ]);
    }
}
