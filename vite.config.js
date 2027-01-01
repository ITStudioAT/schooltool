import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import vue from '@vitejs/plugin-vue';
import vuetify from 'vite-plugin-vuetify';
import path from 'path';

const shouldGenerateSourceMaps = process.env.VITE_SOURCEMAP === 'true';
const ignoredWatchDirectories = new Set(['vendor', 'storage', '.npm-cache', 'tmp', 'undefined']);

export default defineConfig({
    server: {
        host: 'localhost',
        port: 5173,
        strictPort: true,
        hmr: {
            host: 'localhost',
        },
    },


    resolve: {
        alias: {
            '@': path.resolve(import.meta.dirname, 'resources/js'),
        },
        dedupe: ['vuetify'],
    },
    optimizeDeps: {
        // Vuetify's template auto-imports are otherwise discovered when a lazy page opens.
        include: ['vuetify/components/*'],
    },

    plugins: [
        {
            name: 'schooltool-watch-directories',
            apply: 'serve',
            config({ root = process.cwd() }) {
                const watchRoot = path.resolve(root);

                return {
                    server: {
                        watch: {
                            ignored(filePath) {
                                const [directory] = path.relative(watchRoot, filePath).split(path.sep);

                                return ignoredWatchDirectories.has(directory);
                            },
                        },
                    },
                };
            },
        },
        wayfinder(),
        laravel({
            input: [

                'resources/js/apps/homepage.js',
                'resources/js/apps/teachingExplanationGuest.js',
                'resources/js/apps/admin.js',
                'resources/js/apps/webuntisStoffLogin.js',
                'resources/js/apps/application.js',
                'resources/js/apps/matura.js',

            ],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        vuetify({
            autoImport: true, // ✅ Das verhindert die Fehlerhaften Importe wie vuetify/components/VDialog
        }),
    ],

    build: {
        sourcemap: shouldGenerateSourceMaps,
        reportCompressedSize: false,
        rolldownOptions: {
            output: {
                assetFileNames(asset) {
                    if (asset.names.includes('pdf.worker.min.mjs')) {
                        return 'assets/[name]-[hash].js';
                    }

                    return 'assets/[name]-[hash][extname]';
                },
                codeSplitting: {
                    groups: [
                        { name: 'vendor-vue', test: /[\\/]node_modules[\\/](?:@vue[\\/]|(?:vue|vue-router|pinia)[\\/])/ },
                        { name: 'vendor-tiptap', test: /[\\/]node_modules[\\/]@tiptap[\\/]/ },
                        { name: 'vendor-axios', test: /[\\/]node_modules[\\/]axios[\\/]/ },
                    ],
                },
            },
        },
        // After route-level code splitting, the remaining large chunk is mostly Vuetify vendor code.
        chunkSizeWarningLimit: 550,
    }
});
