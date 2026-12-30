<?php

namespace App\Models\Central;

use App\Models\Central\Concerns\ReadOnlyModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSocialLink extends Model
{
    use ReadOnlyModel;

    protected $connection = 'central';

    protected $table = 'user_social_links';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
