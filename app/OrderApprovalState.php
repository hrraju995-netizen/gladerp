<?php

namespace App;

enum OrderApprovalState: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
}
