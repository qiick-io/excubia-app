/** Dismissal kinds accepted by the web and MCP write endpoints. */
export const FINDING_DISMISSAL_KINDS = [
    'accepted_risk',
    'false_positive',
    'fixed_elsewhere',
] as const;

export type FindingDismissalKind = (typeof FINDING_DISMISSAL_KINDS)[number];
