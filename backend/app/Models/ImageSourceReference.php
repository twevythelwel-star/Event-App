<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A historical source reference for a stored image: the archive, museum, photographer, society or
 * organizer collection it came from. `imageable` points at the image record (event media, library
 * photo, or an event for its flyer) and `image_role` names which image when the record is an event.
 */
class ImageSourceReference extends Model
{
    use BelongsToTenant, HasUuids;

    public const KINDS = [
        'archive' => 'Archive',
        'museum' => 'Museum',
        'photographer' => 'Photographer',
        'historical_society' => 'Historical society',
        'organizer_archive' => 'Organizer archive',
        'publisher' => 'Publisher / book',
        'other' => 'Other source',
    ];

    protected $fillable = [
        'imageable_type', 'imageable_id', 'image_role', 'kind', 'title', 'credit', 'url',
        'licence', 'notes', 'created_by',
    ];

    /**
     * @return MorphTo<Model, $this>
     */
    public function imageable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? ucfirst(str_replace('_', ' ', (string) $this->kind));
    }
}
