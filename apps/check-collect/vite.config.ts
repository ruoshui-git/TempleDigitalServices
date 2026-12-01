import { statSync } from 'node:fs';
import { win32 } from 'node:path';
import { fileURLToPath } from 'node:url';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';

const designPath = fileURLToPath(
    new URL('../../packages/design', import.meta.url),
);

function wayfinderCommand(php: string | undefined): string | undefined {
    if (php === undefined) {
        return undefined;
    }

    // Wayfinder accepts a shell command string. Allow only a local php.exe path.
    if (
        process.platform !== 'win32' ||
        !/^[a-z]:[\\/]/i.test(php) ||
        /["'%!^&|<>;#$`*?()\p{Cc}]/u.test(php) ||
        win32.basename(php).toLowerCase() !== 'php.exe' ||
        !statSync(php, { throwIfNoEntry: false })?.isFile()
    ) {
        throw new Error(
            'TDS_WAYFINDER_PHP must be an absolute path to php.exe.',
        );
    }

    return `"${php}" artisan wayfinder:generate`;
}

const wayfinderPhp = wayfinderCommand(process.env.TDS_WAYFINDER_PHP);

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.ts',
                'resources/js/member.ts',
            ],
            refresh: true,
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            command: wayfinderPhp,
            formVariants: true,
        }),
    ]),
    resolve: {
        alias: {
            '@tds/design': designPath,
        },
        dedupe: [
            'vue',
            'vue-i18n',
            '@lucide/vue',
            '@tanstack/vue-table',
            'signature_pad',
        ],
    },
    server: {
        fs: {
            allow: [fileURLToPath(new URL('.', import.meta.url)), designPath],
        },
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
});
