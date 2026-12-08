<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    use HasFactory;

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'customer_id',
        'user_id',
        'invoice_type',
        'invoice_date',
        'subtotal',
        'discount_amount',
        'bill_discount_amount',
        'gst_amount',
        'points_redeemed',
        'points_value',
        'net_amount',
        'payment_mode',
        'is_credit_sale',
        'notes',
        'is_cancelled',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason'
    ];

    protected $casts = [
        'is_credit_sale' => 'boolean',
        'is_cancelled' => 'boolean',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }

    public function saleItems()
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }
}
