<?php

namespace SocialDept\AtpAppview\Hosting\Enums;

/**
 * What a driver can do to the accounts on its PDS.
 */
enum Action: string
{
    case IssueInvite = 'issue_invite';
    case DisableInvites = 'disable_invites';
    case ListAccounts = 'list_accounts';
    case Takedown = 'takedown';
    case Restore = 'restore';
    case Delete = 'delete';
    case TakedownRecord = 'takedown_record';
    case TakedownBlob = 'takedown_blob';
}
