#!/usr/bin/env node
/**
 * Builds the release's OpenVEX v0.2.0 document from the reviewed statements in
 * security/vex-statements.json (app-ui convention F54, the fleet VEX standard).
 *
 *     node scripts/generate-openvex.mjs --tag v1.2.3 --timestamp 2026-12-12T09:30:00Z > excubia-app-v1.2.3.openvex.json
 *
 * The SBOM lists what a release contains; this document says, per advisory, why
 * the release is or is not affected, so a scanner run on the SBOM need not be
 * re-triaged by every consumer. Each statement names the product as the GitHub
 * release (`pkg:github/<repository>@<tag>`) and the vulnerable package, at the
 * version the release lock pins, as its subcomponent.
 *
 * It refuses (exit 1) rather than publish a statement nobody can rely on: a
 * package that is not in the release lock (production packages only, as in the
 * SBOM), a `not_affected` without a justification label, an `affected` without
 * an action statement, or an unknown status.
 *
 * Node 20+, no dependencies; the timestamp comes from the tagged commit so a
 * rerun of the release job builds the same bytes.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const OPENVEX_CONTEXT = 'https://openvex.dev/ns/v0.2.0';

/** OpenVEX v0.2.0 "Status Labels". */
const STATUSES = ['not_affected', 'affected', 'fixed', 'under_investigation'];

/** OpenVEX v0.2.0 "Status Justifications". */
const JUSTIFICATIONS = [
    'component_not_present',
    'vulnerable_code_not_present',
    'vulnerable_code_not_in_execute_path',
    'vulnerable_code_cannot_be_controlled_by_adversary',
    'inline_mitigations_already_exist',
];

/**
 * The production package versions of the release locks, keyed by ecosystem
 * then package name. Dev packages are left out: they are not in the release.
 *
 * @param {{ composerLock?: object, packageLock?: object }} locks
 * @returns {{ composer: Map<string, string>, npm: Map<string, string> }}
 */
export function lockedVersionsOf({ composerLock, packageLock }) {
    const composerVersionsByName = new Map(
        (composerLock?.packages ?? []).map((lockedPackage) => [
            lockedPackage.name,
            String(lockedPackage.version).replace(/^v/, ''),
        ]),
    );
    const npmVersionsByName = new Map(
        Object.entries(packageLock?.packages ?? {})
            .filter(
                ([packagePath, lockedPackage]) =>
                    packagePath.startsWith('node_modules/') &&
                    lockedPackage.dev !== true,
            )
            .map(([packagePath, lockedPackage]) => [
                packagePath.slice(
                    packagePath.lastIndexOf('node_modules/') + 13,
                ),
                lockedPackage.version,
            ]),
    );

    return { composer: composerVersionsByName, npm: npmVersionsByName };
}

/**
 * @param {{ statements: object[] }} statementsSource the parsed security/vex-statements.json
 * @param {{ composer: Map<string, string>, npm: Map<string, string> }} lockedVersions
 * @param {{ repository: string, tag: string, timestamp: string }} release
 * @returns {object} the OpenVEX document
 * @throws {Error} when a statement is incomplete or names a package the release does not contain
 */
export function buildOpenVexDocument(
    statementsSource,
    lockedVersions,
    release,
) {
    const { repository, tag, timestamp } = release;

    if (!/^v\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/.test(tag)) {
        throw new Error(`Release tag "${tag}" is not vX.Y.Z.`);
    }

    if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(timestamp)) {
        throw new Error(
            `Timestamp "${timestamp}" is not an RFC 3339 UTC instant.`,
        );
    }

    const repositoryName = repository.split('/').pop();
    const statements = (statementsSource.statements ?? []).map((statement) => {
        const label = `${statement.vulnerability?.name ?? '?'} in ${statement.package ?? '?'}`;
        const version = lockedVersions[statement.ecosystem]?.get(
            statement.package,
        );

        if (!statement.vulnerability?.name) {
            throw new Error('A statement has no vulnerability name.');
        }

        if (version === undefined) {
            throw new Error(
                `${label}: ${statement.ecosystem} package is not a production package of the release lock; remove the stale statement.`,
            );
        }

        if (!STATUSES.includes(statement.status)) {
            throw new Error(`${label}: unknown status "${statement.status}".`);
        }

        if (
            statement.status === 'not_affected' &&
            !JUSTIFICATIONS.includes(statement.justification)
        ) {
            throw new Error(
                `${label}: not_affected needs a justification label from the OpenVEX spec.`,
            );
        }

        if (statement.status === 'affected' && !statement.action_statement) {
            throw new Error(`${label}: affected needs an action_statement.`);
        }

        const subcomponentPurl = `pkg:${statement.ecosystem}/${statement.package}@${version}`;

        return Object.fromEntries(
            Object.entries({
                vulnerability: statement.vulnerability,
                products: [
                    {
                        '@id': `pkg:github/${repository}@${tag}`,
                        subcomponents: [{ '@id': subcomponentPurl }],
                    },
                ],
                status: statement.status,
                justification: statement.justification,
                impact_statement: statement.impact_statement,
                action_statement: statement.action_statement,
            }).filter(([, value]) => value !== undefined),
        );
    });

    if (statements.length === 0) {
        throw new Error('No reviewed statement: publish no VEX document.');
    }

    return {
        '@context': OPENVEX_CONTEXT,
        '@id': `https://github.com/${repository}/releases/download/${tag}/${repositoryName}-${tag}.openvex.json`,
        author: `https://github.com/${repository.split('/')[0]}`,
        role: 'Document Creator',
        timestamp,
        version: 1,
        tooling: 'scripts/generate-openvex.mjs',
        statements,
    };
}

function argumentValue(name) {
    const position = process.argv.indexOf(`--${name}`);

    return position === -1 ? undefined : process.argv[position + 1];
}

function readJsonIfPresent(filePath) {
    return fs.existsSync(filePath)
        ? JSON.parse(fs.readFileSync(filePath, 'utf8'))
        : undefined;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const root = path.resolve(
        path.dirname(fileURLToPath(import.meta.url)),
        '..',
    );

    try {
        const document = buildOpenVexDocument(
            readJsonIfPresent(
                path.join(root, 'security/vex-statements.json'),
            ) ?? {},
            lockedVersionsOf({
                composerLock: readJsonIfPresent(
                    path.join(root, 'composer.lock'),
                ),
                packageLock: readJsonIfPresent(
                    path.join(root, 'package-lock.json'),
                ),
            }),
            {
                repository:
                    argumentValue('repository') ?? 'qiick-io/excubia-app',
                tag: argumentValue('tag') ?? '',
                timestamp: argumentValue('timestamp') ?? '',
            },
        );

        process.stdout.write(`${JSON.stringify(document, null, 4)}\n`);
    } catch (error) {
        process.stderr.write(`generate-openvex: ${error.message}\n`);
        process.exit(1);
    }
}
