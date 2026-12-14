<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class PrototypeRun extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['participant_token_hash', 'upload_token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'integer',
            'destination' => 'array',
            'sharing_started_at' => 'integer',
            'last_capture_at' => 'integer',
            'location' => 'array',
            'location_expires_at' => 'integer',
        ];
    }

    public function stopSharing(): void
    {
        $this->update([
            'generation' => null,
            'upload_token_hash' => null,
            'sharing_started_at' => null,
            'last_capture_at' => null,
            'location' => null,
            'location_expires_at' => null,
        ]);
    }
}
