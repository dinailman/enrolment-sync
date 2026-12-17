import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, '.', 'API_');

  return {
    server: {
      // The browser only talks to this server, which passes API requests on.
      proxy: { '/api': env['API_URL'] ?? 'http://localhost:8080' },
    },
  };
});
