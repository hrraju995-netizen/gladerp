<?php

namespace App;

enum OpeningStockState: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
}
