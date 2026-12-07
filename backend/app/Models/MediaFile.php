<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Storage;

class MediaFile extends Model
{
    use Prunable;

    protected $fillable = [
        'user_id',
        'publication_id',
        'type',
        'original_path',
        'processed_path',
        'thumbnail_path',
        'duration',
        'width',
        'height',
    ];

    protected $casts = [
        'duration' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
    ];

    protected $appends = ['original_url', 'thumbnail_url'];

    public function publication()
    {
        return $this->belongsTo(Publication::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    // Médias envoyés puis jamais rattachés à une publication : purgés après 24 h (model:prune, routes/console.php)
    public function prunable(): Builder
    {
        return static::whereNull('publication_id')->where('created_at', '<=', now()->subDay());
    }

    // Remplace Prunable::prune() : la suppression revérifie publication_id dans la même requête,
    // pour épargner un média rattaché entre la sélection du lot et sa suppression ; fichiers effacés ensuite seulement
    public function prune(): bool
    {
        $deleted = static::whereKey($this->getKey())->whereNull('publication_id')->delete() > 0;

        if ($deleted) {
            $this->pruning();
        }

        return $deleted;
    }

    protected function pruning(): void
    {
        $paths = array_values(array_filter([$this->original_path, $this->processed_path, $this->thumbnail_path]));

        // l'upload simple écrit sur le disque public, l'upload par morceaux et le traitement sur le disque par défaut
        Storage::delete($paths);
        Storage::disk('public')->delete($paths);
    }

    public function getOriginalUrlAttribute(): ?string
    {
        return $this->original_path ? Storage::url($this->original_path) : null;
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        return $this->thumbnail_path ? Storage::url($this->thumbnail_path) : null;
    }

    public function isVideo(): bool
    {
        return in_array($this->type, ['video', 'short_video']);
    }

    public function isImage(): bool
    {
        return $this->type === 'image';
    }
}
