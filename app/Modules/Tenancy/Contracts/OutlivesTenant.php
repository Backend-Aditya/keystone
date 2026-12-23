<?php

namespace App\Modules\Tenancy\Contracts;

/**
 * Handles events of deleted tenants as well.
 *
 * The record of processed events is deleted with the tenant, so this handler must recognise repeated events itself.
 */
interface OutlivesTenant extends TenantEventHandler {}
