<?php

namespace App;

enum TradeOrderKind: string
{
    case Purchase = 'purchase';
    case Sales = 'sales';
}
