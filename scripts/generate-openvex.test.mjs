/**
 * The release OpenVEX document (app-ui F54): its shape against the OpenVEX
 * v0.2.0 required fields, the refusals that keep an unreliable statement off a
 * release, and the evidence of every reviewed statement still holding in the
 * application source.
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    buildOpenVexDocument,
    lockedVersionsOf,
    OPENVEX_CONTEXT,
} from './generate-openvex.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const reviewedStatements = JSON.parse(
    fs.readFileSync(path.join(root, 'security/vex-statements.json'), 'utf8'),
);
const release = {
    repository: 'qiick-io/excubia-app',
    tag: 'v1.0.0',
    timestamp: '2026-12-12T09:30:00Z',
};
const lockedVersions = lockedVersionsOf({
    composerLock: {
        packages: [{ name: 'laravel/framework', version: 'v13.45.0' }],
        'packages-dev': [{ name: 'pestphp/pest', version: 'v4.1.0' }],
    },
    packageLock: {
        packages: {
            'node_modules/vite': { version: '7.0.0', dev: true },
            'node_modules/react': { version: '19.2.0' },
        },
    },
});
const notAffected = {
    vulnerability: { name: 'GHSA-xxxx-xxxx-xxxx' },
    ecosystem: 'composer',
    package: 'laravel/framework',
    status: 'not_affected',
    justification: 'vulnerable_code_not_in_execute_path',
};

void test('builds a document with every OpenVEX v0.2.0 required field', () => {
    const document = buildOpenVexDocument(
        { statements: [notAffected] },
        lockedVersions,
        release,
    );

    assert.equal(document['@context'], OPENVEX_CONTEXT);
    assert.equal(
        document['@id'],
        'https://github.com/qiick-io/excubia-app/releases/download/v1.0.0/excubia-app-v1.0.0.openvex.json',
    );
    assert.equal(document.author, 'https://github.com/qiick-io');
    assert.equal(document.timestamp, release.timestamp);
    assert.equal(document.version, 1);
    assert.deepEqual(document.statements, [
        {
            vulnerability: { name: 'GHSA-xxxx-xxxx-xxxx' },
            products: [
                {
                    '@id': 'pkg:github/qiick-io/excubia-app@v1.0.0',
                    subcomponents: [
                        { '@id': 'pkg:composer/laravel/framework@13.45.0' },
                    ],
                },
            ],
            status: 'not_affected',
            justification: 'vulnerable_code_not_in_execute_path',
        },
    ]);
});

void test('builds the reviewed statements against the real release lock', () => {
    const document = buildOpenVexDocument(
        reviewedStatements,
        lockedVersionsOf({
            composerLock: JSON.parse(
                fs.readFileSync(path.join(root, 'composer.lock'), 'utf8'),
            ),
        }),
        release,
    );

    assert.ok(document.statements.length > 0);
});

void test('refuses a statement nobody can rely on', () => {
    const refusals = [
        [
            { ...notAffected, package: 'pestphp/pest' },
            /not a production package/,
        ],
        [
            { ...notAffected, ecosystem: 'npm', package: 'vite' },
            /not a production package/,
        ],
        [
            { ...notAffected, justification: undefined },
            /needs a justification label/,
        ],
        [
            { ...notAffected, justification: 'not_used' },
            /needs a justification label/,
        ],
        [
            { ...notAffected, status: 'affected', justification: undefined },
            /needs an action_statement/,
        ],
        [{ ...notAffected, status: 'safe' }, /unknown status/],
        [{ ...notAffected, vulnerability: {} }, /no vulnerability name/],
    ];

    for (const [statement, expectedError] of refusals) {
        assert.throws(
            () =>
                buildOpenVexDocument(
                    { statements: [statement] },
                    lockedVersions,
                    release,
                ),
            expectedError,
        );
    }

    assert.throws(
        () => buildOpenVexDocument({ statements: [] }, lockedVersions, release),
        /No reviewed statement/,
    );
    assert.throws(
        () =>
            buildOpenVexDocument(
                { statements: [notAffected] },
                lockedVersions,
                { ...release, tag: 'latest' },
            ),
        /not vX.Y.Z/,
    );
    assert.throws(
        () =>
            buildOpenVexDocument(
                { statements: [notAffected] },
                lockedVersions,
                {
                    ...release,
                    timestamp: '2026-12-12T10:30:00+01:00',
                },
            ),
        /RFC 3339 UTC/,
    );
});

void test('the application source never uses a symbol a reviewed statement says is unused', () => {
    const sourceDirectories = [
        'app',
        'bootstrap',
        'config',
        'database',
        'resources',
        'routes',
    ];
    const sourceFiles = sourceDirectories.flatMap((directory) =>
        fs
            .readdirSync(path.join(root, directory), {
                recursive: true,
                withFileTypes: true,
            })
            .filter(
                (entry) =>
                    entry.isFile() && /\.(php|ts|tsx|js)$/.test(entry.name),
            )
            .map((entry) => path.join(entry.parentPath, entry.name)),
    );

    for (const statement of reviewedStatements.statements) {
        for (const unusedSymbol of statement.unused_symbols ?? []) {
            const usingFiles = sourceFiles.filter((sourceFile) =>
                fs.readFileSync(sourceFile, 'utf8').includes(unusedSymbol),
            );

            assert.deepEqual(
                usingFiles,
                [],
                `${statement.vulnerability.name}: ${unusedSymbol} is now used; review the statement.`,
            );
        }
    }
});
