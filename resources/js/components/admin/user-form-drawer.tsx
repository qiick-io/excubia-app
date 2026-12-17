import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { useForm } from '@inertiajs/react';
import { useEffect, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import { withSelectedRoles } from '@/components/admin/role-multi-select';
import { RolePicker } from '@/components/admin/role-picker';
import { FormFooterActions } from '@/components/form-footer-actions';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { STRING_LIMITS } from '@/lib/string-limits';
import { timezoneComboboxOptions } from '@/lib/timezone-combobox-options';
import users from '@/routes/users';
import type { AdminRoleRef, AdminUserRow } from '@/types/admin';

const EMPTY_USER_FORM = {
    first_name: '',
    last_name: '',
    email: '',
    username: '',
    timezone: 'UTC',
    password: '',
    is_active: true,
    /** Fleet wire shape (Externa); ExclusiveSuperAdminRoleRule still resolves names server-side. */
    role_ids: [] as number[],
    group_ids: [] as number[],
};

type AssignableGroupRef = {
    id: number;
    name: string;
};

export type UserFormDrawerProps = {
    editing: AdminUserRow | null;
    /** Roles the current user may assign. */
    roles: AdminRoleRef[];
    /** Groups the current user may assign on this drawer. */
    groups?: AssignableGroupRef[];
    /** IANA timezone identifiers for the timezone select. */
    timezones: string[];
    readOnly?: boolean;
    open?: boolean;
    onCancel?: () => void;
    onSuccess?: () => void;
};

/**
 * Drawer form for creating and editing admin users.
 * @param {*} props - Component props.
 * @returns {JSX.Element}
 */
export function UserFormDrawer({
    editing,
    roles,
    groups = [],
    timezones,
    readOnly = false,
    open = true,
    onCancel,
    onSuccess,
}: UserFormDrawerProps) {
    const { t } = useTranslation();
    const form = useForm({ ...EMPTY_USER_FORM });

    const timezoneOptions = useMemo(
        () => timezoneComboboxOptions(timezones, form.data.timezone),
        [timezones, form.data.timezone],
    );
    const isCreate = editing === null;
    // Only a super-admin changes their own access (#151); the server enforces it too.
    const isRolesLocked = editing !== null && !editing.can_change_roles;
    const roleOptions = withSelectedRoles(roles, editing?.roles ?? []);
    // Only groups the actor may assign — never merge the target's other memberships in
    // (those stay server-side and must not be submitted as group_ids).
    const groupOptions = groups;
    const assignableGroupIds = new Set(groupOptions.map((group) => group.id));
    const selectedRoleNames = roleOptions
        .filter((role) => form.data.role_ids.includes(role.id))
        .map((role) => role.name);

    useEffect(() => {
        if (!open) {
            return;
        }

        if (editing) {
            // Fresh object for setDefaults — avoid sharing the setData reference.
            const payload = {
                first_name: editing.first_name,
                last_name: editing.last_name ?? '',
                email: editing.email,
                username: editing.username ?? '',
                timezone: editing.timezone ?? 'UTC',
                password: '',
                is_active: editing.is_active,
                role_ids: editing.roles.map((role) => role.id),
                group_ids: editing.groups
                    .map((group) => group.id)
                    .filter((groupId) => assignableGroupIds.has(groupId)),
            };
            form.setData(payload);
            form.setDefaults({ ...payload });
        } else {
            form.setDefaults({ ...EMPTY_USER_FORM });
            form.reset();
            form.clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open]);

    const submit = (): void => {
        const opts = {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onSuccess?.();
            },
        };

        if (editing) {
            form.transform((data) => {
                const assignableSubmitted = data.group_ids.filter((groupId) =>
                    assignableGroupIds.has(groupId),
                );
                const payload: Record<string, unknown> = {
                    ...data,
                    password: data.password || undefined,
                    group_ids: assignableSubmitted,
                };

                // No assignable groups, or the assignable slice is unchanged: omit
                // group_ids so the server leaves every membership untouched (including
                // groups this actor cannot manage).
                const assignableOnLoad = (editing.groups ?? [])
                    .map((group) => group.id)
                    .filter((groupId) => assignableGroupIds.has(groupId));
                const assignableOnLoadSet = new Set(assignableOnLoad);
                const isAssignableUnchanged =
                    assignableOnLoad.length === assignableSubmitted.length &&
                    assignableSubmitted.every((groupId) =>
                        assignableOnLoadSet.has(groupId),
                    );

                if (groupOptions.length === 0 || isAssignableUnchanged) {
                    delete payload.group_ids;
                }

                return payload;
            });
            form.put(users.update.url(editing.id), opts);
        } else {
            form.transform((data) => ({
                ...data,
                group_ids: data.group_ids.filter((groupId) =>
                    assignableGroupIds.has(groupId),
                ),
            }));
            form.post(users.store.url(), opts);
        }
    };

    const title = editing ? t('users.form.editTitle') : t('users.newUser');

    return (
        <DrawerContent>
            <DrawerHeader>
                <DrawerTitle>{title}</DrawerTitle>
                <DrawerDescription>
                    {editing
                        ? t('users.form.editDescription')
                        : t('users.form.createDescription')}
                </DrawerDescription>
            </DrawerHeader>

            <form
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();

                    if (!readOnly) {
                        submit();
                    }
                }}
            >
                <FormValidationFocus
                    errors={form.errors}
                    isProcessing={form.processing}
                    summary={t('a11y.fixHighlightedFields')}
                />
                <DrawerBody>
                    <p className="mb-4 text-sm text-muted-foreground">
                        {t('users.form.requiredHint')}
                    </p>
                    <FieldGroup className="gap-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field
                                data-invalid={
                                    form.errors.first_name ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="user_first_name">
                                    {t('users.form.firstNameRequired')}
                                </FieldLabel>
                                <Input
                                    id="user_first_name"
                                    value={form.data.first_name}
                                    onChange={(event) =>
                                        form.setData(
                                            'first_name',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    maxLength={STRING_LIMITS.NAME}
                                    disabled={readOnly}
                                    aria-invalid={
                                        form.errors.first_name
                                            ? true
                                            : undefined
                                    }
                                    aria-describedby={
                                        form.errors.first_name
                                            ? 'user-first-name-error'
                                            : undefined
                                    }
                                />
                                <FieldError id="user-first-name-error">
                                    {form.errors.first_name}
                                </FieldError>
                            </Field>
                            <Field
                                data-invalid={
                                    form.errors.last_name ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="user_last_name">
                                    {t('common.lastName')}
                                </FieldLabel>
                                <Input
                                    id="user_last_name"
                                    value={form.data.last_name}
                                    onChange={(event) =>
                                        form.setData(
                                            'last_name',
                                            event.target.value,
                                        )
                                    }
                                    maxLength={STRING_LIMITS.NAME}
                                    disabled={readOnly}
                                    aria-invalid={
                                        form.errors.last_name ? true : undefined
                                    }
                                    aria-describedby={
                                        form.errors.last_name
                                            ? 'user-last-name-error'
                                            : undefined
                                    }
                                />
                                <FieldError id="user-last-name-error">
                                    {form.errors.last_name}
                                </FieldError>
                            </Field>
                        </div>

                        <Field
                            data-invalid={form.errors.email ? true : undefined}
                        >
                            <FieldLabel htmlFor="user_email">
                                {t('users.form.emailRequired')}
                            </FieldLabel>
                            <Input
                                id="user_email"
                                type="email"
                                inputMode="email"
                                value={form.data.email}
                                onChange={(event) =>
                                    form.setData('email', event.target.value)
                                }
                                required
                                maxLength={STRING_LIMITS.EMAIL}
                                disabled={readOnly}
                                autoComplete="email"
                                aria-invalid={
                                    form.errors.email ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.email
                                        ? 'user-email-error'
                                        : 'user_email_hint'
                                }
                            />
                            <FieldDescription id="user_email_hint">
                                {t('users.form.emailHint')}{' '}
                                <code>{'name@example.com'}</code>.
                            </FieldDescription>
                            <FieldError id="user-email-error">
                                {form.errors.email}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.username ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="user_username">
                                {t('users.form.username')}
                            </FieldLabel>
                            <Input
                                id="user_username"
                                value={form.data.username}
                                onChange={(event) =>
                                    form.setData('username', event.target.value)
                                }
                                maxLength={STRING_LIMITS.USERNAME}
                                disabled={readOnly}
                                aria-invalid={
                                    form.errors.username ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.username
                                        ? 'user-username-error'
                                        : undefined
                                }
                            />
                            <FieldError id="user-username-error">
                                {form.errors.username}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.timezone ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="user_timezone">
                                {t('users.form.timezone')}
                            </FieldLabel>
                            <Combobox
                                id="user_timezone"
                                name="timezone"
                                options={timezoneOptions}
                                value={form.data.timezone}
                                onValueChange={(value) =>
                                    form.setData('timezone', value)
                                }
                                disabled={readOnly}
                                required
                                aria-invalid={
                                    form.errors.timezone ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.timezone
                                        ? 'user-timezone-error'
                                        : undefined
                                }
                                className="w-full"
                            />
                            <FieldError id="user-timezone-error">
                                {form.errors.timezone}
                            </FieldError>
                        </Field>

                        <Field
                            data-invalid={
                                form.errors.password ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="user_password">
                                {editing
                                    ? t('users.form.newPasswordOptional')
                                    : t('users.form.passwordRequired')}
                            </FieldLabel>
                            <PasswordInput
                                id="user_password"
                                isNewPassword
                                value={form.data.password}
                                onChange={(event) =>
                                    form.setData('password', event.target.value)
                                }
                                required={isCreate}
                                disabled={readOnly}
                                autoComplete="new-password"
                                hasGenerateButton={isCreate}
                                onGenerated={(password) =>
                                    form.setData('password', password)
                                }
                                aria-invalid={
                                    form.errors.password ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.password
                                        ? 'user-password-error'
                                        : undefined
                                }
                            />
                            <FieldError id="user-password-error">
                                {form.errors.password}
                            </FieldError>
                        </Field>

                        <Field>
                            <div className="flex items-center gap-2">
                                <input
                                    id="user_is_active"
                                    type="checkbox"
                                    className="size-4 rounded border"
                                    checked={form.data.is_active}
                                    onChange={(event) =>
                                        form.setData(
                                            'is_active',
                                            event.target.checked,
                                        )
                                    }
                                    disabled={readOnly}
                                />
                                <FieldLabel
                                    htmlFor="user_is_active"
                                    className="font-normal"
                                >
                                    {t('users.status.active')}
                                </FieldLabel>
                            </div>
                            <FieldError id="user-is-active-error">
                                {form.errors.is_active}
                            </FieldError>
                        </Field>

                        <div className="flex flex-col gap-2">
                            <RolePicker
                                value={selectedRoleNames}
                                onChange={(selectedRoles) =>
                                    form.setData(
                                        'role_ids',
                                        roleOptions
                                            .filter((role) =>
                                                selectedRoles.includes(
                                                    role.name,
                                                ),
                                            )
                                            .map((role) => role.id),
                                    )
                                }
                                roles={roleOptions}
                                isDisabled={readOnly || isRolesLocked}
                                isRequired
                                error={
                                    form.errors.role_ids ??
                                    form.errors['role_ids.0'] ??
                                    // Server ExclusiveSuperAdminRoleRule still keys
                                    // errors on `roles` (name list) for API/MCP aliases.
                                    (
                                        form.errors as Record<
                                            string,
                                            string | undefined
                                        >
                                    ).roles ??
                                    (
                                        form.errors as Record<
                                            string,
                                            string | undefined
                                        >
                                    )['roles.0']
                                }
                            />
                            {isRolesLocked && !readOnly && (
                                <FieldDescription id="user-roles-locked-hint">
                                    {t('users.form.rolesLocked')}
                                </FieldDescription>
                            )}
                        </div>

                        {groupOptions.length > 0 && (
                            <Field
                                data-invalid={
                                    form.errors.group_ids ||
                                    form.errors['group_ids.0']
                                        ? true
                                        : undefined
                                }
                            >
                                <FieldLabel htmlFor="user_group_ids">
                                    {t('users.form.groups')}
                                </FieldLabel>
                                <FieldDescription id="user_groups_hint">
                                    {t('users.form.groupsHint')}
                                </FieldDescription>
                                <div
                                    id="user_group_ids"
                                    className="flex flex-col gap-2"
                                    role="group"
                                    aria-describedby="user_groups_hint"
                                >
                                    {groupOptions.map((group) => {
                                        const isChecked =
                                            form.data.group_ids.includes(
                                                group.id,
                                            );

                                        return (
                                            <label
                                                key={group.id}
                                                className="flex items-center gap-2 text-sm"
                                            >
                                                <input
                                                    type="checkbox"
                                                    className="size-4 rounded border"
                                                    checked={isChecked}
                                                    disabled={
                                                        readOnly ||
                                                        isRolesLocked
                                                    }
                                                    onChange={(event) => {
                                                        form.setData(
                                                            'group_ids',
                                                            event.target.checked
                                                                ? [
                                                                      ...form
                                                                          .data
                                                                          .group_ids,
                                                                      group.id,
                                                                  ]
                                                                : form.data.group_ids.filter(
                                                                      (
                                                                          selectedId,
                                                                      ) =>
                                                                          selectedId !==
                                                                          group.id,
                                                                  ),
                                                        );
                                                    }}
                                                />
                                                <span>{group.name}</span>
                                            </label>
                                        );
                                    })}
                                </div>
                                <FieldError id="user-group-ids-error">
                                    {form.errors.group_ids ??
                                        form.errors['group_ids.0']}
                                </FieldError>
                            </Field>
                        )}
                    </FieldGroup>
                </DrawerBody>

                <DrawerFooter>
                    {readOnly ? (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onCancel?.()}
                        >
                            {t('common.cancel')}
                        </Button>
                    ) : (
                        <FormFooterActions
                            primaryLabel={
                                editing
                                    ? t('users.form.save')
                                    : t('users.form.create')
                            }
                            primaryType="submit"
                            isProcessing={form.processing}
                            onCancel={() => onCancel?.()}
                            data-test="user-form-footer"
                        />
                    )}
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
