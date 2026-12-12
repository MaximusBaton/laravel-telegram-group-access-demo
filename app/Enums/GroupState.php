<?php

namespace App\Enums;

enum GroupState: string
{
    case NotJoined = 'not_joined';
    case InGroup = 'in_group';
    case Left = 'left';
    case RemovalFailed = 'removal_failed';
}
