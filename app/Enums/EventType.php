<?php

namespace App\Enums;

enum EventType: string
{
    case CodeRejected = 'code_rejected';
    case AccessGranted = 'access_granted';
    case AccessExtended = 'access_extended';
    case AccessExpired = 'access_expired';
    case AccessRevoked = 'access_revoked';
    case JoinApproved = 'join_approved';
    case JoinDeclined = 'join_declined';
    case MemberJoined = 'member_joined';
    case MemberLeft = 'member_left';
    case MemberRemoved = 'member_removed';
    case UnlistedMemberJoined = 'unlisted_member_joined';
    case RemovalFailed = 'removal_failed';
    case ReminderSent = 'reminder_sent';
    case ReminderUndeliverable = 'reminder_undeliverable';
    case BotBlocked = 'bot_blocked';
    case BotRightsChanged = 'bot_rights_changed';
    case GroupMigrated = 'group_migrated';
    case PersonalDataErased = 'personal_data_erased';
    case CodesCreated = 'codes_created';
    case CodeRevoked = 'code_revoked';
    case GrantCreated = 'grant_created';
    case GrantRevoked = 'grant_revoked';
    case GroupConnected = 'group_connected';
    case MessageUndeliverable = 'message_undeliverable';
}
