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

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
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
            command: process.env.TDS_WAYFINDER_PHP
                ? '"' +
                  process.env.TDS_WAYFINDER_PHP +
                  '" artisan wayfinder:generate'
                : undefined,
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
