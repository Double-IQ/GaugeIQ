(() => {
    const root = document.documentElement;
    const select = document.getElementById('themeSelect');
    const meta = document.querySelector('meta[name="theme-color"]');
    const media = window.matchMedia('(prefers-color-scheme: dark)');
    const readPreference = () => {
        try { return localStorage.getItem('gaugeiq-theme') || 'system'; }
        catch (_) { return 'system'; }
    };
    const savePreference = theme => {
        try { localStorage.setItem('gaugeiq-theme', theme); } catch (_) {}
    };
    const applyTheme = theme => {
        const dark = theme === 'dark' || (theme === 'system' && media.matches);
        root.dataset.theme = theme === 'system' ? (dark ? 'dark' : 'light') : theme;
        root.style.colorScheme = dark ? 'dark' : 'light';
        root.style.setProperty('--text', dark ? '#f3f4f6' : '#26313f');
        root.style.setProperty('--muted', dark ? '#9ca3af' : '#687586');
        root.style.setProperty('--background', dark ? '#0b1120' : '#e7e9ed');
        root.style.setProperty('--card', dark ? '#111827' : '#f5f6f8');
        root.style.setProperty('--surface', dark ? '#1f2937' : '#e4e7eb');
        root.style.setProperty('--border', dark ? '#374151' : '#cbd1d9');
        root.style.setProperty('--accent', dark ? '#2563eb' : '#26313f');
        if (meta) meta.setAttribute('content', dark ? '#0b1120' : '#e7e9ed');
    };
    const saved = readPreference();
    if (select) {
        select.value = saved;
        select.addEventListener('change', () => {
            const theme = ['system', 'light', 'dark'].includes(select.value) ? select.value : 'system';
            savePreference(theme);
            applyTheme(theme);
        });
    }
    applyTheme(saved);
    const onSystemChange = () => {
        if (readPreference() === 'system') applyTheme('system');
    };
    if (media.addEventListener) media.addEventListener('change', onSystemChange);
    else if (media.addListener) media.addListener(onSystemChange);
})();
 
document.addEventListener('DOMContentLoaded', async () => {
    const form = document.querySelector('form[action="admin-update.php"]');
    if (form) {
        form.addEventListener('submit', event => {
            if (!window.confirm('Install this verified GaugeIQ release now?')) {
                event.preventDefault();
                return;
            }

            // Keep the current page visible while the server performs the
            // update. The progress indicator is intentionally indeterminate:
            // the updater does not expose reliable percentage milestones.
            event.preventDefault();
            const overlay = document.getElementById('gaugeiqUpdateLoadingScreen');
            const submitButton = form.querySelector('button[type="submit"]');
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
            }
            if (overlay) {
                overlay.hidden = false;
                document.body.classList.add('gaugeiq-update-running');
            }
            // Give Safari two rendering opportunities so the overlay is painted
            // before the POST navigation starts (Chromium paints this more eagerly).
            window.requestAnimationFrame(() => {
                window.requestAnimationFrame(() => {
                    window.setTimeout(() => HTMLFormElement.prototype.submit.call(form), 120);
                });
            });
        });
    }

    const status = document.getElementById('adminUpdateStatus');
    const details = document.getElementById('adminUpdateDetails');
    if (!status || !details) return;

    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 8000);
    try {
        // Read public release metadata directly from GitHub. This deliberately
        // bypasses GaugeIQ's PHP worker pool so a long satellite prefetch cannot
        // prevent Admin from discovering a published update.
        const response = await fetch('https://api.github.com/repos/Double-IQ/GaugeIQ/releases/latest', {
            cache: 'no-store',
            signal: controller.signal,
            headers: {
                'Accept': 'application/vnd.github+json',
                'X-GitHub-Api-Version': '2022-11-28'
            }
        });
        if (!response.ok) throw new Error('GitHub release lookup failed.');
        const release = await response.json();
        const tag = String(release.tag_name || '');
        const match = tag.match(/^v([0-9]+\\.[0-9]+\\.[0-9]+(?:-[A-Za-z0-9.-]+)?)$/);
        if (!match || release.draft || release.prerelease || !Array.isArray(release.assets)) {
            throw new Error('GitHub returned an invalid stable release.');
        }

        const latestVersion = match[1];
        const packageName = 'GaugeIQ-' + latestVersion + '.zip';
        const checksumName = packageName + '.sha256';
        const baseUrl = 'https://github.com/Double-IQ/GaugeIQ/releases/download/' + tag + '/';
        const packageReady = release.assets.some(asset =>
            asset.name === packageName && asset.browser_download_url === baseUrl + packageName
        ) && release.assets.some(asset =>
            asset.name === checksumName && asset.browser_download_url === baseUrl + checksumName
        );

        const currentVersion = String(document.body.dataset.gaugeiqVersion || '');
        if (!currentVersion) throw new Error('The installed GaugeIQ version is unavailable.');
        if (!packageReady) {
            status.textContent = 'Version ' + latestVersion + ' was found, but its release package is not ready yet. GaugeIQ will check again later.';
            return;
        }
        if (!/^\\d+\\.\\d+\\.\\d+(?:-[A-Za-z0-9.-]+)?$/.test(currentVersion)) {
            throw new Error('The installed GaugeIQ version is invalid.');
        }
        const compare = (a, b) => {
            const left = a.split(/[.-]/).map(part => /^\\d+$/.test(part) ? Number(part) : part);
            const right = b.split(/[.-]/).map(part => /^\\d+$/.test(part) ? Number(part) : part);
            for (let i = 0; i < Math.max(left.length, right.length); i++) {
                const x = left[i] ?? 0;
                const y = right[i] ?? 0;
                if (x === y) continue;
                if (typeof x === 'number' && typeof y === 'number') return x > y ? 1 : -1;
                return String(x) > String(y) ? 1 : -1;
            }
            return 0;
        };
        if (compare(latestVersion, currentVersion) <= 0) {
            status.textContent = 'GaugeIQ is up to date (v' + currentVersion + ').';
            return;
        }

        document.getElementById('adminLatestVersion').textContent = 'Version ' + latestVersion + ' is available.';
        document.getElementById('adminUpdateVersion').value = latestVersion;
        details.hidden = false;
        status.textContent = '';
    } catch {
        status.textContent = 'Unable to check for GaugeIQ updates right now.';
    } finally {
        window.clearTimeout(timeout);
    }
});
