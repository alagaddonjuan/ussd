<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UssdMenu extends Model
{
    protected $table = 'ussd_menus';
    public $timestamps = false;

    protected $fillable = [
        'client_id',
        'menu_name',
        'is_active',
        'is_archived',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_archived' => 'boolean',
        ];
    }

    /**
     * Safely delete USSD menus along with self-referencing items and saved snapshots.
     *
     * @param  iterable<int, int|string>  $menuIds
     */
    public static function deleteWithRelations(iterable $menuIds): int
    {
        $ids = [];
        foreach ($menuIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = $intId;
            }
        }
        $ids = array_values($ids);

        if ($ids === []) {
            return 0;
        }

        return (int) DB::transaction(function () use ($ids): int {
            if (Schema::hasTable('ussd_menu_items')) {
                UssdMenuItem::query()
                    ->whereIn('menu_id', $ids)
                    ->whereNotNull('parent_item_id')
                    ->update(['parent_item_id' => null]);

                UssdMenuItem::query()
                    ->whereIn('menu_id', $ids)
                    ->delete();
            }

            if (Schema::hasTable('ussd_menu_versions')) {
                UssdMenuVersion::query()
                    ->whereIn('menu_id', $ids)
                    ->delete();
            }

            return static::query()->whereIn('id', $ids)->delete();
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(UssdMenuItem::class, 'menu_id')->orderBy('id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(UssdMenuVersion::class, 'menu_id')->orderByDesc('version_number');
    }
}
