import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

// In docker compose the API runs in the `api` service (API_PROXY_TARGET=http://api:8080);
// locally it is usually on port 8080. The browser always talks to /api on the Vite origin,
// so there is no CORS to configure and the UI never hard-codes the API host.
const apiTarget = process.env.API_PROXY_TARGET ?? 'http://localhost:8080';

// A bind mount from a Windows or macOS host does not deliver file-change events into the
// container, so docker compose turns on polling; otherwise edits on the host never reload.
const usePolling = process.env.VITE_WATCH_POLLING === 'true';

export default defineConfig({
  plugins: [react()],
  server: {
    watch: usePolling ? { usePolling: true, interval: 300 } : undefined,
    proxy: {
      '/api': { target: apiTarget, changeOrigin: true },
    },
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./src/test/setup.ts'],
    restoreMocks: true,
    unstubGlobals: true,
  },
});
