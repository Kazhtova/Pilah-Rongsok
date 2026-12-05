<?php

namespace App;
namespace App\Enums;

enum OrderStatus: string {
    case PENDING = 'pending';
    case BIDDING_ACTIVE = 'bidding_active';
    case ESCROW_LOCKED = 'escrow_locked';
    case ACCEPTED = 'accepted';
    case COMPLETED = 'completed';
    case CANCELED = 'canceled';
}