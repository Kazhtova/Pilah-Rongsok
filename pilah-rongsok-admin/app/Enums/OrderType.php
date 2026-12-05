<?php
namespace App\Enums;

enum OrderType: string {
    case JUAL_BELI = 'jual_beli';
    case HIBAH = 'hibah';
    case LELANG = 'lelang';
}