<?php

namespace App\Models;

use App\Models\Concerns\SerializesDateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    use SerializesDateOnly;

    // Orders M11: date-only columns sent to the browser as the plain stored day (Concerns\SerializesDateOnly)
    protected array $dateOnlyAttributes = ['expense_date'];

    protected $fillable = [
        'organization_id', 'store_id', 'recorded_by',
        'category', 'amount', 'expense_date', 'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'expense_date' => 'date',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
