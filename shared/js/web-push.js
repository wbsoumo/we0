(function ($) {
    'use strict';

    const FIREBASE_WEB_CONFIG = {
        apiKey: "AIzaSyBj7Xc-g1cTWU0O_V8Giq_wO-mDukgtLiU",
        authDomain: "pulse-72929.firebaseapp.com",
        projectId: "pulse-72929",
        storageBucket: "pulse-72929.firebasestorage.app",
        messagingSenderId: "569406537373",
        appId: "1:569406537373:web:c2a0fe2be64c7e14505e74",
        measurementId: "G-7WRZ8FEDZ0"
    };
    const VAPID_KEY = "BJ2BGQNHsCBDfflwJmJCwgAUNmKGJcqeVnT0EZvTYsxerfhYFdC7yFy1OA_qO5HMfHBcIsqepd_rO7V-aaNouG8";

    let initialized = false;
    let messagingInstance = null;
    let swRegistration = null;

    function getDeviceUuid() {
        let id = localStorage.getItem('pf_web_device_uuid');
        if (!id) {
            id = 'web_' + Math.random().toString(36).slice(2, 10) + '_' + Date.now().toString(36);
            localStorage.setItem('pf_web_device_uuid', id);
        }
        return id;
    }

    function updatePushButtonUi(state) {
        const $btn = $('#mgrEnablePushBtn, #admEnablePushBtn');
        if (!$btn.length) return;
        if (state === 'granted') {
            $btn.removeClass('btn-outline-warning btn-warning').addClass('btn-outline-success')
                .html('<i class="fas fa-bell mr-1"></i><span>Alerts On</span>')
                .attr('title', 'Browser push notifications active');
        } else if (state === 'denied') {
            $btn.removeClass('btn-outline-success btn-warning').addClass('btn-outline-secondary')
                .html('<i class="fas fa-bell-slash mr-1"></i><span>Blocked</span>')
                .attr('title', 'Notifications blocked in browser site settings');
        } else {
            $btn.removeClass('btn-outline-success').addClass('btn-warning font-weight-bold')
                .html('<i class="fas fa-bell mr-1"></i><span>Enable Alerts</span>')
                .attr('title', 'Enable real-time browser notifications');
        }
    }

    function playNotificationChime() {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const beep = (freq, startOffset, dur) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.value = freq;
                gain.gain.setValueAtTime(0.14, ctx.currentTime + startOffset);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + startOffset + dur);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(ctx.currentTime + startOffset);
                osc.stop(ctx.currentTime + startOffset + dur);
            };
            beep(880, 0, 0.16);
            beep(1174.66, 0.18, 0.24);
        } catch (_) {}
    }

    async function ensureFirebaseMessaging() {
        if (messagingInstance) return messagingInstance;
        if (typeof firebase === 'undefined' || !firebase.messaging) return null;
        if (!firebase.apps || !firebase.apps.length) {
            firebase.initializeApp(FIREBASE_WEB_CONFIG);
        }
        const PF = window.PulseFlow || {};
        const swPath = (PF.baseUrl || '') + '/firebase-messaging-sw.js';
        if ('serviceWorker' in navigator) {
            swRegistration = await navigator.serviceWorker.register(swPath, {
                scope: (PF.baseUrl || '') + '/'
            });
        }
        messagingInstance = firebase.messaging();
        messagingInstance.onMessage((payload) => {
            const data = (payload && payload.data) ? payload.data : {};
            const notif = (payload && payload.notification) ? payload.notification : {};
            const title = data.title || notif.title || 'PulseFlow Alert';
            const body = data.body || notif.body || '';
            const icon = data.icon_url || notif.icon || ((PF.baseUrl || '') + '/assets/img/logo-pulseflow.png');

            window.__pfLastPushAt = Date.now();
            if (window.PulseFlow && typeof window.PulseFlow.toast === 'function') {
                window.PulseFlow.toast(body || title, 'info', title);
            }
            playNotificationChime();
            if ('Notification' in window && Notification.permission === 'granted') {
                try {
                    const tag = data.notification_id
                        ? ('pf_notif_' + data.notification_id)
                        : (data.event_type ? ('pf_fg_' + data.event_type + '_' + (data.entity_id || '0')) : undefined);
                    const n = new Notification(title, {
                        body,
                        icon,
                        tag
                    });
                    n.onclick = () => {
                        window.focus();
                        if (data.web_url && data.web_url.includes('/session.php') && !window.location.pathname.endsWith('/session.php')) {
                            window.open(data.web_url, '_blank');
                        }
                        n.close();
                    };
                } catch (_) {}
            }
            window.dispatchEvent(new CustomEvent('pf:webpush', { detail: { title, body, data } }));
        });
        return messagingInstance;
    }

    async function syncWebPushToken(interactive) {
        const PF = window.PulseFlow || {};
        if (!('Notification' in window)) {
            updatePushButtonUi('denied');
            return false;
        }
        let perm = Notification.permission;
        if (perm === 'default' && interactive) {
            perm = await Notification.requestPermission();
        }
        updatePushButtonUi(perm);
        if (perm !== 'granted') {
            return false;
        }

        try {
            const msg = await ensureFirebaseMessaging();
            if (!msg) return false;
            const opts = { vapidKey: VAPID_KEY };
            if (swRegistration) opts.serviceWorkerRegistration = swRegistration;
            const token = await msg.getToken(opts);
            if (token && PF.api) {
                PF.api('POST', 'devices/register', {
                    device_uuid: getDeviceUuid(),
                    fcm_token: token,
                    platform: 'web',
                    app_version: 'web-portal'
                });
                return true;
            }
        } catch (err) {
            if (interactive && PF.toast) {
                PF.toast('Unable to register browser push token: ' + (err && err.message ? err.message : 'Check HTTPS/permission.'), 'warning');
            }
        }
        return false;
    }

    function initWebPush() {
        if (!('Notification' in window)) {
            updatePushButtonUi('denied');
            return;
        }
        updatePushButtonUi(Notification.permission);
        if (initialized) return;
        initialized = true;
        if (Notification.permission === 'granted') {
            syncWebPushToken(false);
        }
    }

    $(document).on('click', '#mgrEnablePushBtn, #admEnablePushBtn', function () {
        syncWebPushToken(true).then(ok => {
            if (ok && window.PulseFlow && window.PulseFlow.toast) {
                window.PulseFlow.toast('Browser push notifications enabled!', 'success', 'Alerts Active');
            }
        });
    });

    window.PulseFlowPush = {
        init: initWebPush,
        requestAndSync: (interactive = true) => syncWebPushToken(interactive),
        playChime: playNotificationChime,
        getDeviceUuid
    };
})(jQuery);
