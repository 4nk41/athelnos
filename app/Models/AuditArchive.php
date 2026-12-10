<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One successful upload of a range of activity entries to an operator's
 * archive disk. The highest through_id across rows is the cursor the next
 * audit:archive run starts after, so entries are uploaded once.
 *
 * @property int $id
 * @property int $from_id
 * @property int $through_id
 * @property string $disk
 * @property string $path
 * @property string|null $sha256
 * @property string $format
 * @property int $entries
 * @property int $bytes
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class AuditArchive extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'from_id' => 'integer',
            'through_id' => 'integer',
            'entries' => 'integer',
            'bytes' => 'integer',
        ];
    }
}
