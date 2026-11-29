<?php

namespace App\Models;

use App\Support\Photo;
use Illuminate\Database\Eloquent\Model;

/** A payment channel (cash, GCash, Maya, utang, or custom wallet) with optional QR. */
class PaymentMethod extends Model
{
    protected $fillable = [
        'business_id', 'code', 'label', 'account_name',
        'account_number', 'qr_path', 'is_active', 'sort',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    /** Cash is the built-in default: always active, never removable, never a QR. */
    public function isCash(): bool
    {
        return $this->code === 'cash';
    }

    /** Signed QR URL, or null — cash never carries one. */
    public function qrUrl(int $minutes = 30): ?string
    {
        return $this->isCash() ? null : Photo::signedUrl($this->qr_path, $minutes);
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }
}
