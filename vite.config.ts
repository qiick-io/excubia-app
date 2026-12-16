import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import babel from '@rolldown/plugin-babel';
import tailwindcss from '@tailwindcss/vite';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            refresh: true,
        }),
        inertia(),
        react(),
        babel({
            presets: [reactCompilerPreset()],
        }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
    ]),
    server: {
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
            ],
        },
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            // Registry item (app-ui), formatted upstream; the drift check keeps it in sync.
            'resources/js/components/realtime/*',
            // Registry item (app-ui timeline), formatted upstream; the drift check keeps it in sync.
            'resources/js/components/timeline.tsx',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
            // Synced from the standards pack; CI denyWarnings would fail require-array-sort-compare on .sort().
            'scripts/check-i18n-plurals.mjs',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            'boost.json', // Boost writer format; oxfmt collapses short arrays
            'resources/js/components/ui/*',
            // Registry item (app-ui), formatted upstream; the drift check keeps it in sync.
            'resources/js/components/realtime/*',
            // Registry item (app-ui timeline), formatted upstream; the drift check keeps it in sync.
            'resources/js/components/timeline.tsx',
            'resources/views/mail/*',
            // Verbatim copies of excubia-core contracts (#111), kept byte for byte.
            'tests/Fixtures/core/*',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
