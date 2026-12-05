<?php

namespace App\Enums;

enum GroupMemberRole: string
{
    case LEADER = 'leader';
    case MEMBER = 'member';
}