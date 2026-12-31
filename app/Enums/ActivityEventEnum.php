<?php

declare(strict_types=1);

namespace App\Enums;

use Qiick\Settings\Data\SettingChangeData;

/**
 * Activity-log event names offered by the activity log filter: Spatie's model events plus the
 * manual events written for auth, settings, role, member and permission syncs, push tokens and
 * personal API keys.
 */
enum ActivityEventEnum: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Login = 'login';
    case Logout = 'logout';
    case BrowserSessionsRevoked = 'browser_sessions_revoked';
    case Failed = 'failed';
    case SettingsUpdated = 'settings_updated';
    case SettingsCleared = SettingChangeData::CLEARED;
    case PermissionsSynced = 'permissions_synced';
    case RolesSynced = 'roles_synced';
    case MembersSynced = 'members_synced';
    case TokenRotated = 'token_rotated';
    case TokenRevoked = 'token_revoked';
    case ApiKeyRotated = 'rotated';
    case ApiKeyRevoked = 'revoked';
    case ApiKeyFirstUsed = 'api_key_first_used';
    // One entry per completed user erasure (#381): the case id and the counts, no personal data.
    case ErasureCompleted = 'erasure_completed';
    // One entry per personal data export (#608): who asked and the surface, never the content.
    case PersonalDataExported = 'personal_data_exported';
    // Activity log JSON/CSV download (#669): who exported, filters, format and row count.
    case ActivityExported = 'activity_exported';
    // One entry per scheduled activity log purge: the outcome and the row counts.
    case ActivityPurged = 'activity_purged';
    case WebhookSecretCreated = 'webhook_secret_created';
    case WebhookSecretRotated = 'webhook_secret_rotated';
    // Writes that silence alerts (#431), filterable in the activity log.
    case AlertMuted = 'alert_muted';
    case AlertUnmuted = 'alert_unmuted';
    case MaintenanceWindowCreated = 'maintenance_window_created';
    case MaintenanceWindowDeleted = 'maintenance_window_deleted';
    case FindingDismissed = 'finding_dismissed';
    case FindingRestored = 'finding_restored';
    case FindingResurfaced = 'finding_resurfaced';
    case StatusChanged = 'status_changed';
    case Assigned = 'assigned';
    case Unassigned = 'unassigned';
    case ActivateRegistry = 'activate-registry';
    case AiConversationCreated = 'ai_conversation_created';
    case AiConversationDeleted = 'ai_conversation_deleted';
    case AiConversationPruned = 'ai_conversation_pruned';
    case AiConversationTurn = 'ai_conversation_turn';
    case AiTool = 'ai_tool';
    case AiToolApproval = 'ai_tool_approval';
    case Anonymised = 'anonymised';
    case Bypass = 'bypass';
    case ChainEvidenceInitialised = 'chain-evidence-initialised';
    case ChainInitialisationAcknowledged = 'chain-initialisation-acknowledged';
    case Create = 'create';
    case Erase = 'erase';
    case GroupDelete = 'group-delete';
    case GroupForceDelete = 'group-force-delete';
    case GroupGrantRemoval = 'group-grant-removal';
    case GroupMemberRemoval = 'group-member-removal';
    case GroupMembership = 'group-membership';
    case GroupRestore = 'group-restore';
    case GroupRoleSync = 'group-role-sync';
    case HistoricalBreakAcknowledged = 'historical-break-acknowledged';
    case HistoricalGapsAcknowledged = 'historical-gaps-acknowledged';
    case IdentityConfirmation = 'identity_confirmation';
    case InstanceSuperAdminBootstrap = 'instance-super-admin-bootstrap';
    case LegacyChainCheckpoint = 'legacy_chain_checkpoint';
    case McpCimdDisabled = 'mcp_cimd_disabled';
    case McpCimdEnabled = 'mcp_cimd_enabled';
    case McpOauthDisabled = 'mcp_oauth_disabled';
    case McpOauthEnabled = 'mcp_oauth_enabled';
    case OauthCimdCredentialsRevoked = 'oauth_cimd_credentials_revoked';
    case OauthClientBlocked = 'oauth_client_blocked';
    case OauthClientOrganisationReassigned = 'oauth_client_organisation_reassigned';
    case OauthConsentApproved = 'oauth_consent_approved';
    case OauthConsentDenied = 'oauth_consent_denied';
    case OauthGrantRevoked = 'oauth_grant_revoked';
    case OauthRedirectHostBlocked = 'oauth_redirect_host_blocked';
    case OauthRedirectHostUnblocked = 'oauth_redirect_host_unblocked';
    case OauthRefreshTokenReused = 'oauth_refresh_token_reused';
    case OauthStepUp = 'oauth_step_up';
    case OrganisationSettingsDeleted = 'organisation_settings_deleted';
    case PrincipalActivation = 'principal-activation';
    case ProjectGroupsSynced = 'project_groups_synced';
    case ProjectsSynced = 'projects_synced';
    case Prune = 'prune';
    case Restored = 'restored';
    case Revoke = 'revoke';
    case RoleSync = 'role-sync';
    case TwoFactorChanged = 'two_factor_changed';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
