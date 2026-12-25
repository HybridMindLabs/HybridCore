import fs from 'fs';
import path from 'path';

/**
 * Classifies `@lucide/vue` icon files into three coarse chunks (`icons-core`,
 * `icons-public`, `icons-extra`) so the home page and public layout never
 * download admin-only or extension-only icons, while avoiding dozens of tiny
 * per-icon HTTP requests.
 */
export function buildLucideIconBuckets(rootDir) {
    const entryPath = path.join(rootDir, 'node_modules/@lucide/vue/dist/esm/lucide-vue.mjs');
    const exportToFile = new Map();

    if (fs.existsSync(entryPath)) {
        const src = fs.readFileSync(entryPath, 'utf8');
        for (const match of src.matchAll(/export\s*\{([^}]+)\}\s*from\s*'\.\/icons\/([^']+)';/g)) {
            const file = match[2];
            for (const part of match[1].split(',')) {
                const asMatch = part.match(/as\s+(\w+)/);
                if (asMatch) {
                    exportToFile.set(asMatch[1], file);
                }
            }
        }
    }

    const coreShellFiles = new Set();
    const publicFiles = new Set();

    function collect(dir, intoCore) {
        if (!fs.existsSync(dir)) return;
        for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
            const full = path.join(dir, entry.name);
            if (entry.isDirectory()) {
                if (entry.name === 'Admin') continue;
                collect(full, intoCore);
            } else if (/\.(vue|ts)$/.test(entry.name)) {
                const rel = path.relative(rootDir, full).replace(/\\/g, '/');
                if (rel.includes('/AdminLayout')) continue;
                const isCoreShell =
                    intoCore ||
                    rel.startsWith('resources/js/app.ts') ||
                    rel.startsWith('resources/js/layouts/PublicLayout') ||
                    rel.startsWith('resources/js/components/Layout/') ||
                    rel.startsWith('resources/js/components/Home/') ||
                    rel.startsWith('resources/js/pages/Web/Home.vue') ||
                    rel.includes('/ToastManager.vue') ||
                    rel.includes('/ConfirmDialog.vue') ||
                    rel.includes('/PublicSidebar.vue') ||
                    rel.includes('/GameIcon.vue') ||
                    rel.includes('/achievements.ts');

                const text = fs.readFileSync(full, 'utf8');
                for (const m of text.matchAll(/import\s*\{([^}]+)\}\s*from\s*['"]@lucide\/vue['"]/g)) {
                    for (const part of m[1].split(',')) {
                        const name = part.trim().split(/\s+as\s+/)[0].trim();
                        const iconFile = exportToFile.get(name);
                        if (!iconFile) continue;
                        if (isCoreShell) {
                            coreShellFiles.add(iconFile);
                        } else {
                            publicFiles.add(iconFile);
                        }
                    }
                }
            }
        }
    }

    collect(path.join(rootDir, 'resources/js'), false);

    return function bucketFor(moduleId) {
        const normalized = moduleId.replace(/\\/g, '/');
        const idx = normalized.indexOf('/icons/');
        if (idx === -1) {
            return 'icons-core';
        }
        const file = normalized.slice(idx + '/icons/'.length);
        if (coreShellFiles.has(file)) return 'icons-core';
        if (publicFiles.has(file)) return 'icons-public';
        return 'icons-extra';
    };
}
