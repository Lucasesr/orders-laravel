<?php

namespace App\Enums;

enum OrderEventType: string
{
    case Created = 'created';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Processing = 'processing';
    case Shipped = 'shipped';
}
