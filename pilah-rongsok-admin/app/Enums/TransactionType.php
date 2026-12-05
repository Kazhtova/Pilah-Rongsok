<?php

namespace App\Enums;

enum TransactionType: string {
    case ESCROW_HOLD = 'escrow_hold';
    case ESCROW_RELEASE = 'escrow_release';
    case TOPUP = 'topup';
}