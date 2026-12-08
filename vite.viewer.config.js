import { defineConfig } from 'vite';

// The file viewer is committed ready-built, so servers don't need Node.
export default defineConfig({
    publicDir: false,
    build: {
        outDir: 'public/js',
        emptyOutDir: false,
        lib: { entry: 'resources/js/code-viewer.js', formats: ['es'], fileName: () => 'code-viewer.js' },
    },
});
