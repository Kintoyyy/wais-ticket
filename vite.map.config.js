import { defineConfig } from 'vite';

// The server map is committed ready-built, so servers don't need Node.
export default defineConfig({
    publicDir: false,
    build: {
        outDir: 'public/js',
        emptyOutDir: false,
        minify: true,
        lib: { entry: 'resources/js/server-map.js', formats: ['es'], fileName: () => 'server-map.js' },
    },
});
