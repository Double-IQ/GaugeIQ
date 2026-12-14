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

    try {
        // Use the same first-party endpoint as the dashboard update notice.
        // This avoids browser-side GitHub API/CORS/rate-limit differences.
        const response = await fetch('api/update-check.php', { cache: 'no-store' });
        const data = await response.json();
        if (!response.ok || !data || data.ok !== true) {
            throw new Error(data?.error || 'GaugeIQ update check failed.');
        }

        const currentVersion = String(data.current_version || document.body.dataset.gaugeiqVersion || '');
        const latestVersion = String(data.latest_version || '');
        const validVersion = value => /^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/.test(value);
        if (!validVersion(currentVersion) || !validVersion(latestVersion)) {
            throw new Error('The update service returned an invalid version.');
        }

        if (!data.update_available) {
            return;
        }
        const updatePanel = document.querySelector('.admin-updates-panel');
        if (updatePanel) updatePanel.hidden = false;
        if (data.package_ready !== true) {
            status.textContent = 'Version ' + latestVersion + ' is available, but its verified release package is not ready yet.';
            return;
        }

        document.getElementById('adminLatestVersion').textContent = 'Version ' + latestVersion + ' is available.';
        document.getElementById('adminUpdateVersion').value = latestVersion;
        details.hidden = false;
        status.textContent = '';
    } catch (error) {
        console.warn('GaugeIQ Admin update check failed:', error);
        status.textContent = 'Unable to check for GaugeIQ updates right now.';
    }
});
