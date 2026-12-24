<?php

namespace App\Modules\Tenancy\Contracts;

enum TenantEventType: string
{
    case TenantCreated = 'tenant.created';
    case TenantPlanChanged = 'tenant.plan_changed';
    case TenantDeleted = 'tenant.deleted';
    case MemberAdded = 'member.added';
    case MemberRoleChanged = 'member.role_changed';
    case MemberRemoved = 'member.removed';
    case ApiClientCreated = 'api_client.created';
    case ApiClientRevoked = 'api_client.revoked';
    case WorkspaceCreated = 'workspace.created';
    case WorkspaceRenamed = 'workspace.renamed';
    case WorkspaceDeleted = 'workspace.deleted';
}
