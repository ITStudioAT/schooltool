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
            '@': path.resolve(__dirname, 'resources/js'),  // Resolves the @ to resources/js
        },
        dedupe: ['vuetify'],
    },
    optimizeDeps: {
        // Vuetify's template auto-imports are otherwise discovered when a lazy page opens.
        include: ['vuetify/components/!(VOverflowBtn)', 'vuetify/labs/VDateInput'],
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
                'resources/js/apps/admin.js',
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
        rollupOptions: {
            output: {
                assetFileNames(asset) {
                    if (asset.names.includes('pdf.worker.min.mjs')) {
                        return 'assets/[name]-[hash].js';
                    }

                    return 'assets/[name]-[hash][extname]';
                },
                manualChunks(id) {
                    if (!id.includes('node_modules')) return;

                    if (
                        id.includes('/vue/') ||
                        id.includes('\\vue\\') ||
                        id.includes('@vue') ||
                        id.includes('vue-router') ||
                        id.includes('pinia')
                    ) {
                        return 'vendor-vue';
                    }

                    if (id.includes('@tiptap')) {
                        return 'vendor-tiptap';
                    }

                    if (id.includes('axios')) {
                        return 'vendor-axios';
                    }
                },
            },
        },
        // After route-level code splitting, the remaining large chunk is mostly Vuetify vendor code.
        chunkSizeWarningLimit: 550,
    }
});
