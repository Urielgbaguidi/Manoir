/**
 * Sert `out/` en local avec les mêmes règles d'adresses que l'hébergement
 * (`public/.htaccess`). Lancement : `npm run build`, puis `npm start`.
 */
import { createReadStream, statSync } from "node:fs";
import { createServer } from "node:http";
import path from "node:path";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "out");

const TYPES = {
  ".css": "text/css; charset=utf-8",
  ".html": "text/html; charset=utf-8",
  ".jpeg": "image/jpeg",
  ".jpg": "image/jpeg",
  ".js": "text/javascript; charset=utf-8",
  ".json": "application/json; charset=utf-8",
  ".mp4": "video/mp4",
  ".png": "image/png",
  ".svg": "image/svg+xml",
  ".txt": "text/plain; charset=utf-8",
  ".webp": "image/webp",
  ".woff2": "font/woff2"
};

function fileAt(relativePath) {
  const file = path.join(root, relativePath);
  if (file !== root && !file.startsWith(root + path.sep)) return null;
  return statSync(file, { throwIfNoEntry: false })?.isFile() ? file : null;
}

/** Fichier à servir pour une adresse : fichier exact, page, fiche inconnue, ou null (404). */
function resolveFile(pathname) {
  if (pathname === "/") return fileAt("index.html");
  return (
    fileAt(pathname) ??
    fileAt(`${pathname}.html`) ??
    (/^\/rooms\/[^/.]+$/.test(pathname) ? fileAt("rooms/preview.html") : null)
  );
}

export function startServer(port) {
  const server = createServer((request, response) => {
    let pathname;
    const url = new URL(request.url, "http://localhost");
    try {
      pathname = decodeURIComponent(url.pathname);
    } catch {
      response.writeHead(400).end();
      return;
    }

    if (pathname !== "/" && pathname.endsWith("/")) {
      const location = `/${url.pathname.replace(/^\/+|\/+$/g, "")}${url.search}`;
      response.writeHead(301, { Location: location }).end();
      return;
    }

    const file = resolveFile(pathname);
    const served = file ?? fileAt("404.html");
    if (!served) {
      response.writeHead(404).end("Dossier out/ absent : lancer npm run build.");
      return;
    }
    response.writeHead(file ? 200 : 404, {
      "Content-Type": TYPES[path.extname(served).toLowerCase()] ?? "application/octet-stream",
      "Cache-Control": "no-cache"
    });
    createReadStream(served).pipe(response);
  });

  return new Promise((resolve, reject) => {
    server.once("error", reject);
    server.listen(port, "localhost", () => resolve(server));
  });
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const port = Number(process.env.PORT || 3000);
  await startServer(port);
  console.log(`Site exporté : http://localhost:${port}`);
}
