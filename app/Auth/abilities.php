<?php

declare(strict_types=1);

// Every permission ONSLO checks, in one place. See app/Auth/Gate.php.

use App\Auth\Gate;
use App\Auth\Policies\AdminPolicy;
use App\Auth\Policies\DeveloperPolicy;
use App\Auth\Policies\PlanPolicy;
use App\Auth\Policies\StoragePolicy;
use App\Auth\Policies\TeamPolicy;

// Administrators
Gate::define('admin.access', [AdminPolicy::class, 'access']);

// Authorized Developers
Gate::define('developer.access', [DeveloperPolicy::class, 'access']);
Gate::define('developer.app.manage', [DeveloperPolicy::class, 'manageApp']);

// Membership plan features (Admin → Settings → Payment & Plans)
Gate::define('plan.feature', [PlanPolicy::class, 'feature']);

// Storage drives: ownership, team sharing and per-member read/write
Gate::define('storage.view', [StoragePolicy::class, 'view']);
Gate::define('storage.write', [StoragePolicy::class, 'write']);
Gate::define('storage.manage', [StoragePolicy::class, 'manage']);

// Teams: Host Members own their team; Team Managers help run it
Gate::define('team.host', [TeamPolicy::class, 'host']);
Gate::define('team.manage', [TeamPolicy::class, 'manage']);
Gate::define('team.member.manage', [TeamPolicy::class, 'manageMember']);
Gate::define('team.member.role', [TeamPolicy::class, 'assignRole']);
Gate::define('team.activity.view', [TeamPolicy::class, 'viewActivity']);
