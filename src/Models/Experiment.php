<?php

namespace Forcada\Bandit\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An experiment kept in the database. The definition holds the same keys as an entry
 * of the config file.
 *
 * @property string $name
 * @property bool $enabled
 * @property array<string, mixed> $definition
 */
class Experiment extends Model
{
    protected $table = 'bandit_experiments';

    protected $guarded = [];

    protected $attributes = [
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'definition' => 'array',
        ];
    }

    public function getConnectionName()
    {
        return config('bandit.connection') ?? parent::getConnectionName();
    }
}
