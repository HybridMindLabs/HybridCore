import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { resolve } from 'path';
import extensionTailwindSources from './vite/extension-tailwind-sources.js';
import { buildLucideIconBuckets } from './vite/lucide-icon-buckets.js';

const lucideBucketFor = buildLucideIconBuckets(import.meta.dirname);

export default defineConfig({
    plugins: [
        // Runs before tailwindcss(): expands the marker in app.css into one
        // @source line per installed extension, so installing an extension
        // never requires editing the core's stylesheet.
        extensionTailwindSources(import.meta.dirname),
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            ssr: 'resources/js/ssr.ts',
            refresh: ['resources/views/**', 'routes/**'],
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        tailwindcss(),
    ],
    resolve: {
        alias: {
            '@': resolve(import.meta.dirname, 'resources/js'),
        },
        dedupe: [
            '@codemirror/state',
            '@codemirror/view',
            '@codemirror/language',
            'codemirror',
        ],
    },
    build: {
        rolldownOptions: {
            output: {
                codeSplitting: {
                    groups: [
                        {
                            name: 'codemirror',
                            test: /@?codemirror/,
                        },
                        {
                            name: 'highcharts',
                            test: /highcharts/,
                        },
                        {
                            name: 'marked',
                            test: /marked/,
                        },
                        // Split Lucide icons into three cache-friendly buckets:
                        // icons-core (home + public layout), icons-public
                        // (other public/account pages), and icons-extra
                        // (admin + extension-only icons).
                        {
                            debugName: 'icons',
                            name: (moduleId) => lucideBucketFor(moduleId),
                            test: /@lucide\/vue/,
                        },
                    ],
                },
            },
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
