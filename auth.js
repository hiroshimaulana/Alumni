/**
 * Istanbul University MIS Alumni Portal
 * Dynamic Role-Based Navigation, Session Manager & Frontend Route Guard (/auth.js)
 *
 * Roles:
 * - Guest (unauthenticated): Public links + Login & Register
 * - Student (STUDENT): Public links + My Dashboard + My Profile + Student badge + Logout
 * - Alumni (ALUMNI): Public links + Post a Job + My Dashboard + My Profile + Alumni badge + Logout
 * - Admin (ADMIN): Relevant links + prominent Admin Panel (with live pending badge) + My Profile + Admin badge + Logout
 */
(function () {
    'use strict';

    var TOKEN_KEY   = 'iu_auth_token';
    var USER_KEY    = 'iu_auth_user';
    var PENDING_KEY = 'iu_admin_pending_count';

    function getToken() {
        try {
            return localStorage.getItem(TOKEN_KEY) || '';
        } catch (e) {
            return '';
        }
    }

    function getUser() {
        try {
            var raw = localStorage.getItem(USER_KEY);
            if (!raw) return null;
            var parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
            return null;
        }
    }

    function getPendingCount() {
        try {
            var val = parseInt(localStorage.getItem(PENDING_KEY) || '0', 10);
            return isNaN(val) || val < 0 ? 0 : val;
        } catch (e) {
            return 0;
        }
    }

    function setPendingCount(count) {
        try {
            localStorage.setItem(PENDING_KEY, String(Math.max(0, Number(count) || 0)));
        } catch (e) {
            // Ignore
        }
        renderNavbar();
    }

    function setSession(token, user) {
        try {
            localStorage.setItem(TOKEN_KEY, token || '');
            localStorage.setItem(USER_KEY, JSON.stringify(user || null));
        } catch (e) {
            // Ignore
        }
        renderNavbar();
    }

    function clearSession() {
        try {
            localStorage.removeItem(TOKEN_KEY);
            localStorage.removeItem(USER_KEY);
            localStorage.removeItem(PENDING_KEY);
        } catch (e) {
            // Ignore
        }
        renderNavbar();
    }

    async function authFetch(url, options) {
        var opts = Object.assign({}, options || {});
        var headers = Object.assign({}, opts.headers || {});
        var token = getToken();
        if (token) {
            headers['Authorization'] = 'Bearer ' + token;
        }
        opts.headers = headers;
        return fetch(url, opts);
    }

    async function logout(redirectTo) {
        var token = getToken();
        try {
            if (token) {
                await fetch('/api/logout', {
                    method: 'POST',
                    headers: {
                        'Authorization': 'Bearer ' + token,
                        'Content-Type': 'application/json'
                    },
                    body: '{}'
                });
            }
        } catch (e) {
            // Continue local cleanup
        } finally {
            clearSession();
            window.location.href = redirectTo || '/login';
        }
    }

    function escapeHtml(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function roleDisplayLabel(role) {
        var r = String(role || '').toUpperCase();
        if (r === 'ADMIN') return 'Admin';
        if (r === 'ALUMNI') return 'Alumni';
        if (r === 'STUDENT') return 'Student';
        return role || 'Member';
    }

    function dashboardPathForRole(role) {
        var r = String(role || '').toUpperCase();
        if (r === 'ADMIN') return '/admin';
        if (r === 'ALUMNI') return '/dashboard/alumni';
        if (r === 'STUDENT') return '/dashboard/student';
        return '/dashboard';
    }

    function isLinkActive(currentPath, targetHref) {
        var cleanHref = targetHref.split('#')[0].split('?')[0] || '/';
        if (cleanHref === '/') {
            return currentPath === '/' || currentPath === '/pages/index.html';
        }
        if (cleanHref === '/admin' && (currentPath === '/admin' || currentPath === '/admin/approvals' || currentPath === '/pages/admin.html')) {
            return true;
        }
        return currentPath === cleanHref;
    }

    function buildMenuItems(role) {
        if (!role) {
            // Guest navigation
            return [
                { href: '/', label: 'Home' },
                { href: '/pages/directory.html', label: 'Directory' },
                { href: '/job-postings', label: 'Career Hub' },
                { href: '/pages/events.html', label: 'Events' },
                { href: '/about', label: 'About' }
            ];
        }

        var r = String(role).toUpperCase();
        if (r === 'STUDENT') {
            return [
                { href: '/', label: 'Home' },
                { href: '/pages/directory.html', label: 'Directory' },
                { href: '/job-postings', label: 'Career Hub' },
                { href: '/pages/events.html', label: 'Events' },
                { href: '/dashboard/student', label: 'My Dashboard' },
                { href: '/profile', label: 'My Profile' }
            ];
        }

        if (r === 'ALUMNI') {
            return [
                { href: '/', label: 'Home' },
                { href: '/pages/directory.html', label: 'Directory' },
                { href: '/job-postings', label: 'Career Hub' },
                { href: '/dashboard/alumni#post-job', label: 'Post Opportunity' },
                { href: '/dashboard/alumni', label: 'My Dashboard' },
                { href: '/profile', label: 'My Profile' }
            ];
        }

        // ADMIN navigation
        return [
            { href: '/', label: 'Home' },
            { href: '/pages/directory.html', label: 'Directory' },
            { href: '/job-postings', label: 'Career Hub' },
            { href: '/admin', label: 'Admin Panel', isAdminPanel: true },
            { href: '/profile', label: 'My Profile' }
        ];
    }

    function renderNavbar() {
        var nav = document.getElementById('site-nav');
        if (!nav) return;

        var token = getToken();
        var user = getUser();
        var activeRole = (token && user && user.role) ? String(user.role).toUpperCase() : '';
        var currentPath = window.location.pathname || '/';
        var items = buildMenuItems(activeRole);
        var pendingCount = getPendingCount();

        nav.innerHTML = '';

        for (var i = 0; i < items.length; i++) {
            var item = items[i];
            var a = document.createElement('a');
            a.href = item.href;

            if (item.isAdminPanel) {
                a.className = 'nav-admin-link' + (isLinkActive(currentPath, item.href) ? ' active' : '');
                var badgeHtml = pendingCount > 0
                    ? ' <span class="nav-pending-badge" title="' + pendingCount + ' pending approvals">' + pendingCount + '</span>'
                    : '';
                a.innerHTML = '<span>' + escapeHtml(item.label) + '</span>' + badgeHtml;
            } else {
                a.textContent = item.label;
                if (isLinkActive(currentPath, item.href)) {
                    a.className = 'active';
                }
            }

            if (isLinkActive(currentPath, item.href)) {
                a.setAttribute('aria-current', 'page');
            }
            nav.appendChild(a);
        }

        if (activeRole) {
            var group = document.createElement('span');
            group.className = 'nav-auth-group';

            var chip = document.createElement('span');
            chip.className = 'nav-user-chip';
            var initial = escapeHtml(((user.name || user.email || 'U').trim()[0] || 'U').toUpperCase());
            var thumbHtml = user.avatarUrl
                ? '<img src="' + escapeHtml(user.avatarUrl) + '" alt="" style="width:24px;height:24px;border-radius:50%;object-fit:cover;vertical-align:middle;">'
                : '<span style="display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;border-radius:50%;background:#00733E;color:#fff;font-size:11px;font-weight:700;">' + initial + '</span>';
            chip.innerHTML =
                thumbHtml +
                '<span class="nav-user-name">' + escapeHtml(user.name || user.email) + '</span>' +
                '<span class="role-badge role-badge--' + escapeHtml(activeRole) + '">' + escapeHtml(roleDisplayLabel(activeRole)) + '</span>';

            var logoutBtn = document.createElement('button');
            logoutBtn.type = 'button';
            logoutBtn.className = 'btn-nav-logout';
            logoutBtn.id = 'navLogoutBtn';
            logoutBtn.textContent = 'Logout';
            logoutBtn.addEventListener('click', function () {
                logout('/login');
            });

            group.appendChild(chip);
            group.appendChild(logoutBtn);
            nav.appendChild(group);
        } else {
            var guestGroup = document.createElement('span');
            guestGroup.className = 'nav-auth-group';

            var loginLink = document.createElement('a');
            loginLink.href = '/login';
            loginLink.textContent = 'Login';
            if (currentPath === '/login') {
                loginLink.className = 'active';
                loginLink.setAttribute('aria-current', 'page');
            }

            var regLink = document.createElement('a');
            regLink.href = '/register';
            regLink.textContent = 'Register';
            if (currentPath === '/register') {
                regLink.className = 'active';
                regLink.setAttribute('aria-current', 'page');
            }

            guestGroup.appendChild(loginLink);
            guestGroup.appendChild(regLink);
            nav.appendChild(guestGroup);
        }
    }

    function renderAccessDeniedView(reasonText, fallbackHref, fallbackLabel) {
        var mainEl = document.querySelector('main') || document.body;
        // Also hide hero banner if on a static admin page
        var hero = document.querySelector('.hero-banner');
        if (hero) hero.style.display = 'none';

        mainEl.innerHTML =
            '<div class="auth-shell">' +
                '<div class="auth-card">' +
                    '<span class="eyebrow">403 Access Denied</span>' +
                    '<h1>Access Restricted</h1>' +
                    '<p class="auth-sub">' + escapeHtml(reasonText) + '</p>' +
                    '<div style="display: flex; gap: 12px; flex-wrap: wrap;">' +
                        '<a href="' + escapeHtml(fallbackHref || '/') + '" class="btn btn-primary">' + escapeHtml(fallbackLabel || 'Go to My Workspace') + '</a>' +
                        '<a href="/" class="btn btn-secondary">Back to Home</a>' +
                    '</div>' +
                '</div>' +
            '</div>';
    }

    /**
     * Frontend route protection matching the dynamic navigation rules.
     */
    function enforceRouteGuard() {
        var path = window.location.pathname || '/';
        var token = getToken();
        var user = getUser();
        var role = (token && user && user.role) ? String(user.role).toUpperCase() : '';

        // Pages that handle their own inline 403/redirect logic still align with these rules
        var adminOnlyPaths = ['/admin', '/admin/approvals', '/pages/admin.html', '/users', '/users/create'];
        var isUsersDetail = /^\/users\/\d+/.test(path);

        if (adminOnlyPaths.indexOf(path) !== -1 || isUsersDetail) {
            if (!role) {
                window.location.href = '/login?next=' + encodeURIComponent(path);
                return false;
            }
            if (role !== 'ADMIN') {
                // Allow /users/{ownId} view if self, otherwise deny
                if (isUsersDetail && path === ('/users/' + Number(user.id))) {
                    return true;
                }
                if (!document.getElementById('adminAccessDenied')) {
                    renderAccessDeniedView(
                        'Signed in as ' + (user.name || user.email) + ' (' + roleDisplayLabel(role) + '). Only Admin accounts may access this page.',
                        dashboardPathForRole(role),
                        'Go to My Dashboard'
                    );
                }
                return false;
            }
            return true;
        }

        if (path === '/profile' || path === '/dashboard' || path === '/applications') {
            if (!role) {
                window.location.href = '/login?next=' + encodeURIComponent(path);
                return false;
            }
            return true;
        }

        if (path === '/dashboard/student') {
            if (!role) {
                window.location.href = '/login?next=%2Fdashboard%2Fstudent';
                return false;
            }
            if (role !== 'STUDENT' && role !== 'ADMIN') {
                if (!document.getElementById('roleAccessDenied')) {
                    renderAccessDeniedView(
                        'This Student Dashboard is restricted to Student accounts.',
                        dashboardPathForRole(role),
                        'Open My Alumni Dashboard'
                    );
                }
                return false;
            }
            return true;
        }

        if (path === '/dashboard/alumni' || path === '/job-postings/create') {
            if (!role) {
                window.location.href = '/login?next=' + encodeURIComponent(path);
                return false;
            }
            if (role !== 'ALUMNI' && role !== 'ADMIN') {
                if (!document.getElementById('roleAccessDenied')) {
                    renderAccessDeniedView(
                        'Only Alumni and Admin accounts can access Alumni opportunity publishing tools.',
                        dashboardPathForRole(role),
                        'Open My Student Dashboard'
                    );
                }
                return false;
            }
            return true;
        }

        return true;
    }

    async function verifyStoredSession() {
        var token = getToken();
        if (!token) return;

        try {
            var res = await authFetch('/api/profile', { method: 'GET' });
            if (res.status === 401) {
                clearSession();
                enforceRouteGuard();
                return;
            }
            if (res.ok) {
                var data = await res.json();
                if (data && data.user) {
                    setSession(token, data.user);
                    if (String(data.user.role || '').toUpperCase() === 'ADMIN') {
                        var adminRes = await authFetch('/api/admin', { method: 'GET' });
                        if (adminRes.ok) {
                            var adminJson = await adminRes.json();
                            if (adminJson && adminJson.data && typeof adminJson.data.pending_count === 'number') {
                                setPendingCount(adminJson.data.pending_count);
                            }
                        }
                    }
                }
            }
        } catch (e) {
            // Keep cached session if offline
        }
    }

    window.PortalAuth = {
        getToken: getToken,
        getUser: getUser,
        getPendingCount: getPendingCount,
        setPendingCount: setPendingCount,
        setSession: setSession,
        clearSession: clearSession,
        authFetch: authFetch,
        logout: logout,
        renderNavbar: renderNavbar,
        enforceRouteGuard: enforceRouteGuard,
        dashboardPathForRole: dashboardPathForRole,
        renderAccessDeniedView: renderAccessDeniedView
    };

    function boot() {
        renderNavbar();
        enforceRouteGuard();
        verifyStoredSession();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
