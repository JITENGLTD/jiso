<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Rbac\CommunityUnitService;
use App\Domain\Rbac\DisputeService;
use App\Domain\Rbac\EscalationService;
use App\Domain\Rbac\GeographicAreaService;
use App\Domain\Rbac\GroupManagementService;
use App\Domain\Rbac\JurisdictionService;
use App\Domain\Rbac\RelocationService;
use App\Domain\Rbac\RbacService;
use App\Domain\Rbac\SanctionService;

/**
 * RBAC + Jurisdiction administration API.
 *
 * Endpoints for managing roles, permissions, jurisdiction assignments,
 * user roles, disputes, sanctions, and group moderation.
 */
final class RbacController extends Controller
{
    /* ------------------------------------------------------------------ */
    /* Roles                                                              */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/roles */
    public function roles(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.roles.read');

        $rows = Db::all('SELECT * FROM `roles` WHERE `is_active` = 1 ORDER BY `name` ASC');
        return ['items' => array_map(static function (array $r): array {
            return ['id' => (int) $r['id'], 'key' => (string) $r['key'], 'name' => (string) $r['name'],
                'description' => (string) $r['description'], 'scope_level' => (string) $r['scope_level'],
                'is_system' => (bool) ($r['is_system'] ?? 0), 'is_active' => (bool) ($r['is_active'] ?? 0)];
        }, $rows)];
    }

    /** POST /api/v1/rbac/roles */
    public function createRole(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.roles.write');

        $data = $this->validate($request, [
            'key' => 'required|string|max:40',
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:255',
            'scope_level' => 'required|string|in:system,state,lga,community,group',
        ]);

        $now = Db::now();
        $exists = Db::one('SELECT `id` FROM `roles` WHERE `key` = ? LIMIT 1', [$data['key']]);
        if ($exists !== null) {
            throw HttpException::conflict("Role '{$data['key']}' already exists.");
        }

        $id = Db::insert('roles', [
            'key' => $data['key'],
            'name' => (string) $data['name'],
            'description' => (string) ($data['description'] ?? ''),
            'scope_level' => $data['scope_level'],
            'is_system' => 0,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        RbacService::clearCache();

        Audit::log('role.create', Auth::id(), 'role', $id, ['key' => $data['key'], 'scope_level' => $data['scope_level']]);
        return ['id' => (int) $id, 'key' => $data['key']];
    }

    /* ------------------------------------------------------------------ */
    /* Permissions                                                        */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/permissions */
    public function permissions(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.permissions.read');

        $rows = Db::all('SELECT * FROM `permissions` WHERE `is_active` = 1 ORDER BY `category`, `name` ASC');
        return ['items' => array_map(static function (array $r): array {
            return ['id' => (int) $r['id'], 'key' => (string) $r['key'], 'name' => (string) $r['name'],
                'description' => (string) $r['description'], 'category' => (string) $r['category'],
                'scope_level' => (string) $r['scope_level'], 'is_active' => (bool) ($r['is_active'] ?? 0)];
        }, $rows)];
    }

    /** POST /api/v1/rbac/permissions */
    public function createPermission(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.permissions.write');

        $data = $this->validate($request, [
            'key' => 'required|string|max:80',
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:60',
            'scope_level' => 'required|string|in:system,state,lga,community,group',
        ]);

        $now = Db::now();
        $exists = Db::one('SELECT `id` FROM `permissions` WHERE `key` = ? LIMIT 1', [$data['key']]);
        if ($exists !== null) {
            throw HttpException::conflict("Permission '{$data['key']}' already exists.");
        }

        $id = Db::insert('permissions', [
            'key' => $data['key'],
            'name' => (string) $data['name'],
            'description' => (string) ($data['description'] ?? ''),
            'category' => (string) ($data['category'] ?? 'general'),
            'scope_level' => $data['scope_level'],
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        RbacService::clearCache();

        Audit::log('permission.create', Auth::id(), 'permission', $id, ['key' => $data['key']]);
        return ['id' => (int) $id, 'key' => $data['key']];
    }

    /** POST /api/v1/rbac/roles/{roleKey}/permissions/{permKey} */
    public function assignPermission(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.permissions.write');

        $roleKey = (string) $params['roleKey'];
        $permKey = (string) $params['permKey'];

        $role = Db::one('SELECT `id` FROM `roles` WHERE `key` = ? LIMIT 1', [$roleKey]);
        if ($role === null) {
            throw HttpException::notFound('Role not found.');
        }
        $perm = Db::one('SELECT `id` FROM `permissions` WHERE `key` = ? LIMIT 1', [$permKey]);
        if ($perm === null) {
            throw HttpException::notFound('Permission not found.');
        }

        $now = Db::now();
        $existing = Db::one('SELECT 1 FROM `role_permissions` WHERE `role_id` = ? AND `permission_id` = ? LIMIT 1',
            [(int) $role['id'], (int) $perm['id']]);
        if ($existing === null) {
            Db::insert('role_permissions', [
                'role_id' => (int) $role['id'],
                'permission_id' => (int) $perm['id'],
                'created_at' => $now,
            ]);
        }

        RbacService::clearCache();

        Audit::log('role.permission.assign', Auth::id(), 'role', (int) $role['id'], [
            'permission' => $permKey,
        ]);

        return ['role' => $roleKey, 'permission' => $permKey, 'assigned' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Jurisdictions                                                      */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/states */
    public function states(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        return ['items' => JurisdictionService::states()];
    }

    /** GET /api/v1/rbac/states/{code}/lgas */
    public function lgas(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $state = Db::one('SELECT `id` FROM `states` WHERE `code` = ? LIMIT 1', [(string) $params['code']]);
        if ($state === null) {
            throw HttpException::notFound('State not found.');
        }
        return ['items' => JurisdictionService::lgas((int) $state['id'])];
    }

    /** GET /api/v1/rbac/lgas/{lgaId}/wards */
    public function wards(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        return ['items' => JurisdictionService::wards((int) $params['lgaId'])];
    }

    /** POST /api/v1/rbac/states */
    public function createState(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');

        $data = $this->validate($request, [
            'name' => 'required|string|max:120',
            'code' => 'required|string|max:10',
        ]);

        $id = JurisdictionService::createState($data['name'], $data['code'], Auth::id());
        RbacService::clearCache();
        return ['id' => $id];
    }

    /** POST /api/v1/rbac/lgas */
    public function createLga(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');

        $data = $this->validate($request, [
            'name' => 'required|string|max:120',
            'code' => 'required|string|max:10',
            'state_id' => 'required|int',
        ]);

        $id = JurisdictionService::createLga($data['name'], $data['code'], (int) $data['state_id'], Auth::id());
        RbacService::clearCache();
        return ['id' => $id];
    }

    /** POST /api/v1/rbac/wards */
    public function createWard(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');

        $data = $this->validate($request, [
            'name' => 'required|string|max:120',
            'code' => 'required|string|max:10',
            'lga_id' => 'required|int',
        ]);

        $id = JurisdictionService::createWard($data['name'], $data['code'], (int) $data['lga_id'], Auth::id());
        RbacService::clearCache();
        return ['id' => $id];
    }

    /** GET /api/v1/rbac/users/{userId}/jurisdiction */
    public function userJurisdiction(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $userId = (int) $params['userId'];
        $jur = RbacService::userJurisdiction($userId);
        if ($jur === null) {
            throw HttpException::notFound('No jurisdiction assigned to this user.');
        }
        return $jur;
    }

    /** POST /api/v1/rbac/users/{userId}/jurisdiction */
    public function setUserJurisdiction(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');

        $userId = (int) $params['userId'];
        $data = $this->validate($request, [
            'state_id' => 'required|int',
            'lga_id' => 'required|int',
            'ward_id' => 'required|int',
            'community_unit_id' => 'nullable|int',
        ]);

        RbacService::setJurisdiction(
            $userId,
            (int) $data['state_id'],
            (int) $data['lga_id'],
            (int) $data['ward_id'],
            $data['community_unit_id'] ?? null,
            Auth::id()
        );
        RbacService::clearCache();

        return ['user_id' => $userId, 'updated' => true];
    }

    /* ------------------------------------------------------------------ */
    /* User Roles                                                         */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/users/{userId}/roles */
    public function userRoles(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.user_roles.read');
        $userId = (int) $params['userId'];
        return ['items' => RbacService::userRoles($userId)];
    }

    /** POST /api/v1/rbac/users/{userId}/roles */
    public function assignUserRole(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.user_roles.write');

        $userId = (int) $params['userId'];
        $data = $this->validate($request, [
            'role_key' => 'required|string|max:40',
            'scope_type' => 'required|string|in:system,state,lga,community,group',
            'scope_id' => 'nullable|int',
            'expires_at' => 'nullable|string|max:40',
        ]);

        RbacService::grantRole($userId, $data['role_key'], $data['scope_type'],
            $data['scope_id'] ?? null, Auth::id(), $data['expires_at'] ?? null);
        RbacService::clearCache();

        return ['user_id' => $userId, 'role_key' => $data['role_key'], 'assigned' => true];
    }

    /** DELETE /api/v1/rbac/users/{userId}/roles/{roleKey} */
    public function removeUserRole(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.user_roles.write');

        $userId = (int) $params['userId'];
        $roleKey = (string) $params['roleKey'];
        $scopeType = (string) $request->query('scope_type', 'system');
        $scopeId = $request->query('scope_id');
        $scopeId = $scopeId === null || $scopeId === '' ? null : (int) $scopeId;

        RbacService::revokeRole($userId, $roleKey, $scopeType, $scopeId, Auth::id());
        RbacService::clearCache();

        return ['user_id' => $userId, 'role_key' => $roleKey, 'revoked' => true];
    }

    /* ------------------------------------------------------------------ */
    /* My permissions                                                     */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/my-permissions */
    public function myPermissions(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.my_permissions.read');
        return ['permissions' => RbacService::userPermissions(Auth::id())];
    }

    /** GET /api/v1/rbac/my-jurisdiction */
    public function myJurisdiction(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.my_jurisdiction.read');
        $jur = RbacService::userJurisdiction(Auth::id());
        if ($jur === null) {
            return ['jurisdiction' => null];
        }
        return ['jurisdiction' => $jur];
    }

    /** GET /api/v1/rbac/users-in-jurisdiction */
    public function usersInJurisdiction(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.users_in_jurisdiction.read');
        $scopeType = (string) $request->query('scope_type', RbacService::SCOPE_COMMUNITY);
        $scopeId = $request->query('scope_id');
        $scopeId = $scopeId === null || $scopeId === '' ? null : (int) $scopeId;
        return ['items' => RbacService::usersInJurisdiction(Auth::id(), $scopeType, $scopeId)];
    }

    /* ------------------------------------------------------------------ */
    /* Disputes                                                           */
    /* ------------------------------------------------------------------ */

    /** POST /api/v1/rbac/disputes */
    public function fileDispute(Request $request): array
    {
        $actorId = Auth::id();
        $data = $this->validate($request, [
            'respondent_id' => 'required|int',
            'title' => 'required|string|max:160',
            'description' => 'required|string|max:4000',
            'priority' => 'nullable|int|min:1|max:100',
        ]);
        return DisputeService::file($actorId, (int) $data['respondent_id'], (string) $data['title'],
            (string) $data['description'], (int) ($data['priority'] ?? DisputeService::PRIORITY_MEDIUM));
    }

    /** GET /api/v1/rbac/disputes */
    public function listDisputes(Request $request): array
    {
        $actorId = Auth::id();
        $filters = [];
        if ($request->query('status') !== null) {
            $filters['status'] = (string) $request->query('status');
        }
        if ($request->query('complainant_id') !== null) {
            $filters['complainant_id'] = (int) $request->query('complainant_id');
        }
        $page = $this->pagination($request, 25, 100);
        return DisputeService::list($actorId, $filters, $page['limit'], $page['offset']);
    }

    /** GET /api/v1/rbac/disputes/{id} */
    public function getDispute(Request $request, array $params): array
    {
        DisputeService::requireManage(Auth::id(), (int) $params['id']);
        return DisputeService::find((int) $params['id']);
    }

    /** POST /api/v1/rbac/disputes/{id}/review */
    public function reviewDispute(Request $request, array $params): array
    {
        return DisputeService::review((int) $params['id'], Auth::id());
    }

    /** POST /api/v1/rbac/disputes/{id}/resolve */
    public function resolveDispute(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'resolution' => 'required|string|max:2000',
        ]);
        return DisputeService::resolve((int) $params['id'], Auth::id(), (string) $data['resolution']);
    }

    /** POST /api/v1/rbac/disputes/{id}/reject */
    public function rejectDispute(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'reason' => 'required|string|max:2000',
        ]);
        return DisputeService::reject((int) $params['id'], Auth::id(), (string) $data['reason']);
    }

    /** POST /api/v1/rbac/disputes/{id}/escalate */
    public function escalateDispute(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'to_level' => 'required|string|in:lga,state,system',
            'reason' => 'required|string|max:255',
        ]);
        return EscalationService::escalate((int) $params['id'], Auth::id(), (string) $data['to_level'],
            (string) $data['reason']);
    }

    /** GET /api/v1/rbac/disputes/{id}/escalations */
    public function disputeEscalations(Request $request, array $params): array
    {
        DisputeService::requireManage(Auth::id(), (int) $params['id']);
        return ['escalations' => EscalationService::escalationsForDispute((int) $params['id'])];
    }

    /* ------------------------------------------------------------------ */
    /* Sanctions                                                          */
    /* ------------------------------------------------------------------ */

    /** POST /api/v1/rbac/sanctions */
    public function applySanction(Request $request): array
    {
        $actorId = Auth::id();
        $data = $this->validate($request, [
            'user_id' => 'required|int',
            'type' => 'required|string|in:warning,mute,restrict,suspend,ban,freeze_wallet',
            'reason' => 'required|string|max:500',
            'scope_type' => 'required|string|in:system,state,lga,community,group',
            'scope_id' => 'nullable|int',
            'expires_at' => 'nullable|string|max:40',
            'dispute_id' => 'nullable|int',
        ]);

        return SanctionService::apply($actorId, (int) $data['user_id'], (string) $data['type'],
            (string) $data['reason'], (string) $data['scope_type'],
            $data['scope_id'] ?? null, $data['expires_at'] ?? null,
            $data['dispute_id'] ?? null);
    }

    /** POST /api/v1/rbac/sanctions/{id}/lift */
    public function liftSanction(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'reason' => 'nullable|string|max:500',
        ]);
        SanctionService::lift((int) $params['id'], Auth::id(), (string) ($data['reason'] ?? ''));
        return ['lifted' => true];
    }

    /** GET /api/v1/rbac/users/{userId}/sanctions */
    public function userSanctions(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.sanctions.read');
        return ['sanctions' => SanctionService::activeForUser((int) $params['userId'])];
    }

    /* ------------------------------------------------------------------ */
    /* Groups                                                             */
    /* ------------------------------------------------------------------ */

    /** POST /api/v1/rbac/groups */
    public function createGroup(Request $request): array
    {
        $actorId = Auth::id();
        $data = $this->validate($request, [
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:255',
            'privacy' => 'nullable|string|in:public,private',
            'who_can_post' => 'nullable|string|in:all,members,admins',
        ]);
        return GroupManagementService::createGroup($actorId, (string) $data['name'],
            (string) ($data['description'] ?? ''), (string) ($data['privacy'] ?? 'public'),
            (string) ($data['who_can_post'] ?? 'all'));
    }

    /** GET /api/v1/rbac/groups/{id} */
    public function getGroup(Request $request, array $params): array
    {
        return GroupManagementService::groupDetail((int) $params['id'], Auth::id());
    }

    /** POST /api/v1/rbac/groups/{id}/moderators */
    public function setGroupModerator(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'user_id' => 'required|int',
            'assign' => 'required|bool',
        ]);
        GroupManagementService::setModerator((int) $params['id'], Auth::id(), (int) $data['user_id'], (bool) $data['assign']);
        return ['updated' => true];
    }

    /** POST /api/v1/rbac/groups/{id}/subgroups */
    public function createSubgroup(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:255',
            'is_private' => 'nullable|bool',
            'parent_id' => 'nullable|int',
        ]);
        return GroupManagementService::createSubgroup(Auth::id(), (int) $params['id'], (string) $data['name'],
            (string) ($data['description'] ?? ''), (bool) ($data['is_private'] ?? false),
            $data['parent_id'] ?? null);
    }

    /** POST /api/v1/rbac/subgroups/{id}/members */
    public function addSubgroupMember(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'user_id' => 'required|int',
        ]);
        GroupManagementService::addSubgroupMember(Auth::id(), (int) $params['id'], (int) $data['user_id']);
        return ['added' => true];
    }

    /** DELETE /api/v1/rbac/subgroups/{id}/members/{userId} */
    public function removeSubgroupMember(Request $request, array $params): array
    {
        GroupManagementService::removeSubgroupMember(Auth::id(), (int) $params['id'], (int) $params['userId']);
        return ['removed' => true];
    }

    /** GET /api/v1/rbac/groups/{id}/members */
    public function groupMembers(Request $request, array $params): array
    {
        $page = $this->pagination($request, 25, 100);
        return GroupManagementService::groupMembers((int) $params['id'], Auth::id(), $page['limit'], $page['offset']);
    }

    /* ------------------------------------------------------------------ */
    /* Ward Path                                                          */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/wards/{wardId}/path */
    public function wardPath(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $wardId = (int) $params['wardId'];
        $path = GeographicAreaService::wardPath($wardId);
        if ($path === null) {
            throw HttpException::notFound('Ward not found.');
        }
        return ['path' => $path];
    }

    /* ------------------------------------------------------------------ */
    /* Geographic Areas (recursive hierarchy)                             */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/geographic-areas */
    public function geographicAreas(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $type = $request->query('type');
        $parentId = $request->query('parent_id');
        $parentId = $parentId === null || $parentId === '' ? null : (int) $parentId;
        if ($type !== null) {
            return ['items' => GeographicAreaService::byType((string) $type, $parentId)];
        }
        if ($parentId !== null) {
            return ['items' => GeographicAreaService::children($parentId)];
        }
        return ['items' => GeographicAreaService::roots()];
    }

    /** GET /api/v1/rbac/geographic-areas/{id} */
    public function geographicArea(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $area = GeographicAreaService::area((int) $params['id']);
        if ($area === null) {
            throw HttpException::notFound('Geographic area not found.');
        }
        return ['area' => $area];
    }

    /** POST /api/v1/rbac/geographic-areas */
    public function createGeographicArea(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');

        $data = $this->validate($request, [
            'type' => 'required|string|in:country,state,senatorial_district,lga,ward,community,estate',
            'name' => 'required|string|max:120',
            'code' => 'required|string|max:20',
            'parent_id' => 'nullable|int',
        ]);

        $id = GeographicAreaService::createArea(
            (string) $data['type'],
            (string) $data['name'],
            (string) $data['code'],
            Auth::id(),
            $data['parent_id'] ?? null
        );
        RbacService::clearCache();
        return ['id' => $id];
    }

    /** POST /api/v1/rbac/geographic-areas/{id}/deactivate */
    public function deactivateGeographicArea(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');
        GeographicAreaService::deactivate((int) $params['id'], Auth::id());
        RbacService::clearCache();
        return ['deactivated' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Community Units                                                    */
    /* ------------------------------------------------------------------ */

    /** GET /api/v1/rbac/community-units */
    public function communityUnits(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $wardId = $request->query('ward_id');
        $wardId = $wardId === null || $wardId === '' ? null : (int) $wardId;
        $status = $request->query('status');
        $page = $this->pagination($request, 25, 100);
        return CommunityUnitService::list($wardId, $status, $page['limit'], $page['offset']);
    }

    /** GET /api/v1/rbac/community-units/{id} */
    public function communityUnit(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        return ['unit' => CommunityUnitService::find((int) $params['id'])];
    }

    /** POST /api/v1/rbac/community-units */
    public function requestCommunityUnit(Request $request): array
    {
        $data = $this->validate($request, [
            'ward_id' => 'required|int',
            'name' => 'required|string|max:120',
            'type' => 'required|string',
        ]);
        return ['unit' => CommunityUnitService::request(
            Auth::id(),
            (int) $data['ward_id'],
            (string) $data['name'],
            (string) $data['type']
        )];
    }

    /** GET /api/v1/rbac/community-units/types */
    public function communityUnitTypes(Request $request): array
    {
        return ['types' => CommunityUnitService::types()];
    }

    /** POST /api/v1/rbac/community-units/{id}/review */
    public function reviewCommunityUnit(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');
        $data = $this->validate($request, [
            'action' => 'required|string|in:approve,reject',
            'note' => 'nullable|string|max:255',
        ]);
        return ['unit' => CommunityUnitService::review(
            (int) $params['id'],
            Auth::id(),
            (string) $data['action'],
            (string) ($data['note'] ?? '')
        )];
    }

    /* ------------------------------------------------------------------ */
    /* Relocations                                                        */
    /* ------------------------------------------------------------------ */

    /** POST /api/v1/rbac/relocations */
    public function requestRelocation(Request $request): array
    {
        $data = $this->validate($request, [
            'to_state_id' => 'required|int',
            'to_lga_id' => 'required|int',
            'to_ward_id' => 'required|int',
            'to_community_unit_id' => 'nullable|int',
            'to_address' => 'nullable|string|max:500',
            'reason' => 'nullable|string|max:500',
        ]);
        return ['request' => RelocationService::request(
            Auth::id(),
            (int) $data['to_state_id'],
            (int) $data['to_lga_id'],
            (int) $data['to_ward_id'],
            $data['to_community_unit_id'] ?? null,
            $data['to_address'] ?? null,
            $data['reason'] ?? null
        )];
    }

    /** GET /api/v1/rbac/relocations */
    public function listRelocations(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $userId = $request->query('user_id');
        $userId = $userId === null || $userId === '' ? null : (int) $userId;
        $status = $request->query('status');
        $page = $this->pagination($request, 25, 100);
        return RelocationService::list($userId, $status, $page['limit'], $page['offset']);
    }

    /** GET /api/v1/rbac/relocations/{id} */
    public function getRelocation(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        return ['request' => RelocationService::findRequest((int) $params['id'])];
    }

    /** POST /api/v1/rbac/relocations/{id}/review */
    public function reviewRelocation(Request $request, array $params): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.write');
        $data = $this->validate($request, [
            'action' => 'required|string|in:approve,reject',
            'note' => 'nullable|string|max:500',
        ]);
        return ['request' => RelocationService::review(
            (int) $params['id'],
            Auth::id(),
            (string) $data['action'],
            (string) ($data['note'] ?? '')
        )];
    }

    /** POST /api/v1/rbac/relocations/{id}/cancel */
    public function cancelRelocation(Request $request, array $params): array
    {
        RelocationService::cancel((int) $params['id'], Auth::id());
        return ['cancelled' => true];
    }

    /** GET /api/v1/rbac/relocations/current */
    public function currentRelocation(Request $request): array
    {
        $jur = RelocationService::currentJurisdiction(Auth::id());
        return ['jurisdiction' => $jur];
    }

    /** GET /api/v1/rbac/relocations/history */
    public function relocationHistory(Request $request): array
    {
        RbacService::require(Auth::id(), 'rbac.jurisdiction.read');
        $userId = $request->query('user_id');
        $userId = $userId === null || $userId === '' ? null : (int) $userId;
        if ($userId === null) {
            $userId = Auth::id();
        }
        return ['history' => RelocationService::history($userId)];
    }
}
