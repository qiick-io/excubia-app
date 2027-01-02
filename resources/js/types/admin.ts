/** Normalized Laravel paginator shape used across admin list views. */
export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links?: { url: string | null; label: string; active: boolean }[];
};

/** Permission names grouped by resource (`can-create-users` → `users`) for the role form. */
export type PermissionGroup = {
    section: string;
    label: string;
    permissions: string[];
};

/** Generic id/label pair for admin select components. */
export type AdminRoleRef = {
    id: number;
    name: string;
    /** The translated name of a built-in role, from the server (#430). */
    label?: string;
};

export type AdminGroupRef = {
    id: string;
    name: string;
};

export type AdminUserRef = {
    id: number;
    name: string;
    email: string;
};

/** One row of `App\Http\Resources\UserResource`. */
export type AdminUserRow = {
    id: string;
    first_name: string;
    last_name: string | null;
    /** First and last name. */
    name: string;
    email: string;
    username: string | null;
    timezone: string;
    is_active: boolean;
    is_sso_linked: boolean;
    email_verified_at: string | null;
    roles: AdminRoleRef[];
    groups: AdminGroupRef[];
    can_update: boolean;
    /** False on your own account unless you are a super-admin (#151). */
    can_change_roles: boolean;
    can_delete: boolean;
    created_at: string;
    updated_at: string;
};

/** One row of `App\Http\Resources\UserGroupResource`. */
export type AdminGroupRow = AdminGroupRef & {
    public_id: string;
    slug: string;
    description: string | null;
    users_count?: number;
    /** False when the group has more members than its preview: saving keeps them. */
    is_user_list_complete?: boolean;
    /** False when the group covers more project groups than its preview: saving keeps them. */
    is_project_group_list_complete?: boolean;
    project_groups_count?: number;
    roles: AdminRoleRef[];
    users?: AdminUserRef[];
    can_update: boolean;
    can_delete: boolean;
    can_restore?: boolean;
    can_force_delete?: boolean;
    /** False on a group you belong to unless you are a super-admin (#151). */
    can_change_roles: boolean;
    /** Project groups whose projects the members see (#253). */
    project_groups?: { id: number; name: string }[];
    deleted_at?: string | null;
    created_at: string;
    updated_at: string;
};

/** A project as a project group lists it. */
type AdminProjectRef = {
    id: string;
    name: string;
};

/** One row of `App\Http\Resources\ProjectGroupResource` (#252). */
export type AdminProjectGroupRow = {
    id: number;
    public_id: string;
    name: string;
    slug: string;
    description: string | null;
    /** Only the projects the current user can see. */
    projects: AdminProjectRef[];
    can_update: boolean;
    can_delete: boolean;
    created_at: string;
    updated_at: string;
};

/** One row of `App\Http\Resources\RoleResource`. */
export type AdminRoleRow = {
    id: number;
    name: string;
    is_built_in: boolean;
    can_edit: boolean;
    permissions_count?: number;
    permissions?: string[];
    created_at: string;
    updated_at: string;
};

/** One row of `App\Http\Resources\PermissionResource`. */
export type AdminPermissionRow = {
    id: number;
    name: string;
    guard_name: string;
    /** Names of the roles that hold the permission. */
    roles: string[];
    created_at: string;
    updated_at: string;
};

type AdminActivityLogCauser = {
    id: string;
    name: string;
    email: string;
};

type AdminActivityLogSubject = {
    type: string;
    id: string | null;
    label: string;
};

/** One activity log entry (`ActivityLogResource`). */
export type AdminActivityLogRow = {
    public_id: string;
    event: string | null;
    description: string;
    log_name: string | null;
    created_at: string;
    causer: AdminActivityLogCauser | null;
    subject: AdminActivityLogSubject | null;
    changes: Record<string, unknown>;
    properties: {
        ip: string | null;
        user_agent: string | null;
        meta?: Record<string, unknown>;
    };
};
