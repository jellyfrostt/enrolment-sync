import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

// In docker compose the API runs in the `api` service (API_PROXY_TARGET=http://api:8080);
// locally it is usually on port 8080. The browser always talks to /api on the Vite origin,
// so there is no CORS to configure and the UI never hard-codes the API host.
const apiTarget = process.env.API_PROXY_TARGET ?? 'http://localhost:8080';

export default defineConfig({
  plugins: [react()],
  server: {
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
