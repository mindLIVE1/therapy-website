// @ts-check
import { defineConfig } from "astro/config";
import tailwindcss from "@tailwindcss/vite";
import sitemap from "@astrojs/sitemap";

// Update this to the final production domain before launch.
const SITE = "https://www.elena-roehrborn.de";

// https://astro.build/config
export default defineConfig({
  site: SITE,
  trailingSlash: "ignore",
  integrations: [
    sitemap({
      filter: (page) => !page.includes("/icon-qa"),
      i18n: {
        defaultLocale: "de",
        locales: { de: "de-DE" },
      },
    }),
  ],
  vite: {
    plugins: [tailwindcss()],
    // Only the explicit contact-preview launcher supplies this loopback port.
    // Ordinary builds and the ALL-INKL deployment have no development proxy.
    server: {
      strictPort: Boolean(process.env.CONTACT_PREVIEW_PHP_PORT),
      proxy: process.env.CONTACT_PREVIEW_PHP_PORT
        ? {
            "/api/contact.php": `http://127.0.0.1:${Number(process.env.CONTACT_PREVIEW_PHP_PORT)}`,
            "/__contact-preview": `http://127.0.0.1:${Number(process.env.CONTACT_PREVIEW_PHP_PORT)}`,
          }
        : undefined,
    },
  },
});
