/**
 * TDS WEBAUTHN THUMBPRINT & BIOMETRIC AUTHENTICATION CLIENT
 * Supports Apple iOS (Face ID & Touch ID), Android Fingerprints, Windows Hello, and Mac Touch ID
 */

const TDSBiometric = (function () {
    // Helper: Base64URL string to ArrayBuffer
    function base64UrlToBuffer(base64Url) {
        if (!base64Url) return new ArrayBuffer(0);
        let base64 = base64Url.replace(/-/g, '+').replace(/_/g, '/');
        while (base64.length % 4) {
            base64 += '=';
        }
        const binary = window.atob(base64);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    }

    // Helper: ArrayBuffer to Base64URL string
    function bufferToBase64Url(buffer) {
        const bytes = new Uint8Array(buffer);
        let binary = '';
        for (let i = 0; i < bytes.byteLength; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=/g, '');
    }

    // Hardware support cache (0ms subsequent checks)
    let _supportedCache = null;
    let _supportPromise = null;

    // Shared fast GPS cache (0ms if already acquired by TDSLocation or previous fix within 3 mins)
    let _lastCoords = null;
    let _coordsTime = 0;
    const GPS_CACHE_TTL = 180000;

    function readSharedGps() {
        if (window.TDSLocation && typeof window.TDSLocation.getCached === 'function') {
            const c = window.TDSLocation.getCached(GPS_CACHE_TTL);
            if (c && c.latitude && c.longitude) {
                _lastCoords = { latitude: c.latitude, longitude: c.longitude };
                _coordsTime = Date.now();
                return _lastCoords;
            }
        }
        if (_lastCoords && (Date.now() - _coordsTime < GPS_CACHE_TTL)) {
            return _lastCoords;
        }
        try {
            const raw = sessionStorage.getItem('tds_fast_gps');
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed && parsed.lat && parsed.lng && (Date.now() - (parsed.ts || 0)) < GPS_CACHE_TTL) {
                    _lastCoords = { latitude: parsed.lat, longitude: parsed.lng };
                    _coordsTime = parsed.ts;
                    return _lastCoords;
                }
            }
        } catch (_) {}
        return null;
    }

    function saveSharedGps(lat, lng, accuracy = 0) {
        _lastCoords = { latitude: lat, longitude: lng };
        _coordsTime = Date.now();
        try {
            sessionStorage.setItem('tds_fast_gps', JSON.stringify({ lat, lng, acc: accuracy, ts: _coordsTime }));
        } catch (_) {}
    }

    // Prefetched Challenge Options Cache for Authentication & Clocking
    let _prefetchedAuth = null;
    let _prefetchedAuthTime = 0;
    let _prefetchingAuthPromise = null;

    // Prefetched Challenge Options Cache for Registration (Preserves iOS Safari user activation)
    let _prefetchedReg = null;
    let _prefetchedRegTime = 0;
    let _prefetchingRegPromise = null;

    // Check if device supports platform biometrics (0ms if cached)
    async function isSupported() {
        if (_supportedCache !== null) return _supportedCache;
        if (!window.PublicKeyCredential || !PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable) {
            _supportedCache = false;
            return false;
        }
        if (_supportPromise) return _supportPromise;

        _supportPromise = (async () => {
            try {
                _supportedCache = await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
                return _supportedCache;
            } catch (e) {
                _supportedCache = false;
                return false;
            } finally {
                _supportPromise = null;
            }
        })();

        return _supportPromise;
    }

    // Pre-warm GPS in background using instant Wi-Fi/Cell fix (~200ms) + shared TDSLocation
    function warmupGps() {
        if (!navigator.geolocation) return;
        if (window.TDSLocation && typeof window.TDSLocation.warmup === 'function') {
            window.TDSLocation.warmup();
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (pos) => saveSharedGps(pos.coords.latitude, pos.coords.longitude, pos.coords.accuracy),
            () => {},
            { enableHighAccuracy: false, timeout: 2500, maximumAge: 180000 }
        );
    }

    // Ultra-fast coordinate resolution (0ms if cached, max 1.8s fallback — NEVER stalls fingerprint!)
    function getCoordinates() {
        const cached = readSharedGps();
        if (cached) {
            return Promise.resolve(cached);
        }

        if (window.TDSLocation && typeof window.TDSLocation.getFastPosition === 'function') {
            return window.TDSLocation.getFastPosition(1800)
                .then((pos) => {
                    if (pos && pos.coords) {
                        saveSharedGps(pos.coords.latitude, pos.coords.longitude, pos.coords.accuracy);
                        return { latitude: pos.coords.latitude, longitude: pos.coords.longitude };
                    }
                    return _lastCoords || { latitude: null, longitude: null };
                })
                .catch(() => _lastCoords || { latitude: null, longitude: null });
        }

        return new Promise((resolve) => {
            if (!navigator.geolocation) {
                resolve(_lastCoords || { latitude: null, longitude: null });
                return;
            }
            let settled = false;
            const done = (val) => { if (!settled) { settled = true; resolve(val); } };
            const hardCap = setTimeout(() => done(_lastCoords || { latitude: null, longitude: null }), 1800);

            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    clearTimeout(hardCap);
                    saveSharedGps(pos.coords.latitude, pos.coords.longitude, pos.coords.accuracy);
                    done({ latitude: pos.coords.latitude, longitude: pos.coords.longitude });
                },
                () => {
                    clearTimeout(hardCap);
                    done(_lastCoords || { latitude: null, longitude: null });
                },
                { enableHighAccuracy: false, timeout: 1700, maximumAge: 180000 }
            );
        });
    }

    // Pre-fetch authentication challenge & options in background with device-scoped credential optimization
    async function prefetchAuth() {
        if (_prefetchingAuthPromise) return _prefetchingAuthPromise;

        _prefetchingAuthPromise = (async () => {
            try {
                let savedCred = '';
                try { savedCred = localStorage.getItem('tds_bio_cred_id') || ''; } catch(_) {}
                const optUrl = '/api/biometric_options.php?action=auth_options' + (savedCred ? '&device_cred=' + encodeURIComponent(savedCred) : '');
                const resp = await fetch(optUrl, { cache: 'no-store' });
                const data = await resp.json();
                if (data && data.status === 'success') {
                    _prefetchedAuth = data;
                    _prefetchedAuthTime = Date.now();
                }
            } catch (_) {}
            _prefetchingAuthPromise = null;
        })();

        return _prefetchingAuthPromise;
    }

    // Get Auth Options (Instant 0ms if prefetched, otherwise fallback to network)
    async function getAuthOptions() {
        if (_prefetchedAuth && (Date.now() - _prefetchedAuthTime < 240000)) {
            const opt = _prefetchedAuth;
            _prefetchedAuth = null;
            setTimeout(prefetchAuth, 300);
            return opt;
        }

        if (_prefetchingAuthPromise) {
            await _prefetchingAuthPromise;
            if (_prefetchedAuth && (Date.now() - _prefetchedAuthTime < 240000)) {
                const opt = _prefetchedAuth;
                _prefetchedAuth = null;
                setTimeout(prefetchAuth, 300);
                return opt;
            }
        }

        let savedCred = '';
        try { savedCred = localStorage.getItem('tds_bio_cred_id') || ''; } catch(_) {}
        const optUrl = '/api/biometric_options.php?action=auth_options' + (savedCred ? '&device_cred=' + encodeURIComponent(savedCred) : '');
        const optResp = await fetch(optUrl, { cache: 'no-store' });
        return await optResp.json();
    }

    // Pre-fetch registration challenge in background to keep iOS Safari user gesture active
    async function prefetchRegister() {
        if (_prefetchingRegPromise) return _prefetchingRegPromise;

        _prefetchingRegPromise = (async () => {
            try {
                const resp = await fetch('/api/biometric_options.php?action=register_options', { cache: 'no-store' });
                const data = await resp.json();
                if (data && data.status === 'success') {
                    _prefetchedReg = data;
                    _prefetchedRegTime = Date.now();
                }
            } catch (_) {}
            _prefetchingRegPromise = null;
        })();

        return _prefetchingRegPromise;
    }

    // Get Registration Options (Instant if prefetched, preserving iOS transient user activation)
    async function getRegisterOptions() {
        if (_prefetchedReg && (Date.now() - _prefetchedRegTime < 180000)) {
            const opt = _prefetchedReg;
            _prefetchedReg = null;
            setTimeout(prefetchRegister, 600);
            return opt;
        }

        if (_prefetchingRegPromise) {
            await _prefetchingRegPromise;
            if (_prefetchedReg && (Date.now() - _prefetchedRegTime < 180000)) {
                const opt = _prefetchedReg;
                _prefetchedReg = null;
                setTimeout(prefetchRegister, 600);
                return opt;
            }
        }

        const optResp = await fetch('/api/biometric_options.php?action=register_options', { cache: 'no-store' });
        return await optResp.json();
    }

    // Check enrollment status
    async function getStatus() {
        try {
            const resp = await fetch('/api/biometric_status.php', { cache: 'no-store' });
            return await resp.json();
        } catch (e) {
            return { status: 'error', enrolled: false, devices: [] };
        }
    }

    // Register a new Biometric (iOS Face ID/Touch ID, Android Thumbprint, Windows Hello)
    async function register(deviceName = '') {
        const supported = await isSupported();
        if (!supported) {
            throw new Error("Biometric scanning (Touch ID, Face ID, or Fingerprint) is not supported or not enabled on this device/browser.");
        }

        // 1. Fetch challenge & options from server (pre-fetched in RAM for 0ms delay to keep Safari gesture alive)
        const options = await getRegisterOptions();

        if (!options || options.status !== 'success') {
            throw new Error((options && options.message) || 'Failed to initialize biometric registration.');
        }

        // 2. Format options for WebAuthn API
        const createOptions = {
            challenge: base64UrlToBuffer(options.challenge),
            rp: options.rp,
            user: {
                id: base64UrlToBuffer(options.user.id),
                name: options.user.name,
                displayName: options.user.displayName
            },
            pubKeyCredParams: options.pubKeyCredParams,
            authenticatorSelection: options.authenticatorSelection,
            timeout: options.timeout || 60000,
            attestation: options.attestation || 'none'
        };

        // 3. Trigger native browser Biometric prompt (Apple Face ID/Touch ID, Android thumbprint, Windows Hello)
        let credential;
        try {
            credential = await navigator.credentials.create({ publicKey: createOptions });
        } catch (err) {
            if (err.name === 'NotAllowedError') {
                const isIOS = /iPhone|iPad|iPod/.test(navigator.userAgent);
                if (isIOS) {
                    throw new Error("Biometric registration was not allowed by this iPhone.\n\nPlease verify these iPhone settings:\n1. Face ID or Touch ID & Passcode is turned ON in iPhone Settings.\n2. iCloud Keychain is turned ON in Settings > [Your Name] > iCloud > Passwords & Keychain.\n3. Safari is not in Private Browsing mode.");
                } else {
                    throw new Error("Biometric scan was cancelled or not allowed by your device.");
                }
            }
            throw err;
        }

        if (!credential) {
            throw new Error("Biometric scan cancelled or failed.");
        }

        // 4. Send credential to server
        const regPayload = {
            credential_id: credential.id,
            raw_id: bufferToBase64Url(credential.rawId),
            type: credential.type,
            device_name: deviceName,
            response: {
                clientDataJSON: bufferToBase64Url(credential.response.clientDataJSON),
                attestationObject: bufferToBase64Url(credential.response.attestationObject)
            }
        };

        const saveResp = await fetch('/api/biometric_register.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(regPayload)
        });

        const saveResult = await saveResp.json();
        if (saveResult.status !== 'success') {
            throw new Error(saveResult.message || 'Failed to complete registration on server.');
        }

        // Cache device credential ID locally for instant subsequent authentications
        try {
            localStorage.setItem('tds_bio_cred_id', credential.id);
            if (options && options.user && options.user.name) {
                localStorage.setItem('tds_bio_cred_staff', options.user.name);
            }
        } catch(_) {}

        // Preload next authentication options immediately
        setTimeout(prefetchAuth, 200);

        return saveResult;
    }

    let isClockingInFlight = false;

    // Generate cryptographically random 32-byte challenge locally (0.01ms, zero network wait)
    function generateLocalChallenge() {
        const buf = new Uint8Array(32);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(buf);
        } else {
            for (let i = 0; i < 32; i++) buf[i] = Math.floor(Math.random() * 256);
        }
        return buf;
    }

    // Bank-App Instant Fingerprint/Face ID Clocking (<15ms native hardware prompt — ZERO network wait)
    async function clock(taskComment = '', selectedMode = '', onSlowNetwork = null, currentStaffId = '') {
        if (isClockingInFlight) {
            throw new Error("A clocking request is already being processed. Please wait…");
        }
        isClockingInFlight = true;

        let slowTimer = null;
        try {
            // 1. Launch background GPS acquisition concurrently (0ms wait)
            const coordsPromise = getCoordinates();

            // 2. ZERO-NETWORK INSTANT FAST-PATH (matches native bank apps: <15ms sensor popup!)
            let savedCred = '';
            let savedCredStaff = '';
            try {
                savedCred = localStorage.getItem('tds_bio_cred_id') || '';
                savedCredStaff = localStorage.getItem('tds_bio_cred_staff') || '';
            } catch(_) {}

            const canUseInstantLocal = Boolean(
                savedCred &&
                window.PublicKeyCredential &&
                (!currentStaffId || !savedCredStaff || savedCredStaff === currentStaffId)
            );

            let getOptions = null;

            if (canUseInstantLocal) {
                // Skip ALL network & support checks — invoke built-in OS sensor synchronously on tap!
                getOptions = {
                    challenge: generateLocalChallenge(),
                    rpId: window.location.hostname,
                    allowCredentials: [{
                        type: 'public-key',
                        id: base64UrlToBuffer(savedCred),
                        transports: ['internal']
                    }],
                    userVerification: 'preferred',
                    timeout: 30000
                };
            } else {
                // Fallback path (first time on a new device): check support + fetch options
                const supported = await isSupported();
                if (!supported) {
                    throw new Error("Biometric authentication is not supported on this device/browser.");
                }

                const options = await getAuthOptions();
                if (!options || options.status !== 'success') {
                    throw new Error((options && options.message) || 'Failed to start biometric authentication.');
                }
                if (!options.allowCredentials || options.allowCredentials.length === 0) {
                    throw new Error("No biometric registered for this account. Please click 'Register This Device' first.");
                }

                const allowCreds = options.allowCredentials.map(c => ({
                    type: 'public-key',
                    id: base64UrlToBuffer(c.id),
                    transports: ['internal']
                }));

                if (savedCred) {
                    allowCreds.sort((a, b) => {
                        const aMatch = bufferToBase64Url(a.id) === savedCred;
                        const bMatch = bufferToBase64Url(b.id) === savedCred;
                        return bMatch - aMatch;
                    });
                }

                getOptions = {
                    challenge: base64UrlToBuffer(options.challenge),
                    rpId: options.rpId,
                    allowCredentials: allowCreds,
                    userVerification: options.userVerification || 'preferred',
                    timeout: options.timeout || 30000
                };
            }

            // 3. TRIGGER NATIVE FINGERPRINT / FACE ID SENSOR IMMEDIATELY (<15ms!)
            let assertion;
            try {
                assertion = await navigator.credentials.get({ publicKey: getOptions });
            } catch (err) {
                // If cached device credential was stale/deleted on phone, clear cache so next tap uses fresh server options
                if (canUseInstantLocal && err && (err.name === 'InvalidStateError' || err.name === 'UnknownError')) {
                    try { localStorage.removeItem('tds_bio_cred_id'); localStorage.removeItem('tds_bio_cred_staff'); } catch(_) {}
                    setTimeout(prefetchAuth, 50);
                }
                if (err.name === 'NotAllowedError') {
                    const isIOS = /iPhone|iPad|iPod/.test(navigator.userAgent);
                    if (isIOS) {
                        throw new Error("Biometric verification was not allowed. If using an iPhone, ensure Face ID / Touch ID is permitted in Safari or your Home Screen app.");
                    } else {
                        throw new Error("Biometric verification was cancelled or timed out.");
                    }
                }
                throw err;
            }

            if (!assertion) {
                throw new Error("Biometric verification cancelled.");
            }

            // Cache confirmed credential ID & staff on device for instant future punches
            try {
                localStorage.setItem('tds_bio_cred_id', assertion.id);
                if (currentStaffId) localStorage.setItem('tds_bio_cred_staff', currentStaffId);
            } catch(_) {}

            // 6. Await GPS (which already finished in background while user touched sensor!)
            const coords = await coordsPromise;

            // Trigger slow network indicator if server call takes > 2.5 seconds
            if (typeof onSlowNetwork === 'function') {
                slowTimer = setTimeout(onSlowNetwork, 2500);
            }

            // 7. Post assertion, coordinates, and optional WFH task to server for clocking
            const clockPayload = {
                credential_id: assertion.id,
                latitude: coords ? coords.latitude : null,
                longitude: coords ? coords.longitude : null,
                task: taskComment || '',
                selected_mode: selectedMode || '',
                response: {
                    clientDataJSON: bufferToBase64Url(assertion.response.clientDataJSON),
                    authenticatorData: bufferToBase64Url(assertion.response.authenticatorData),
                    signature: bufferToBase64Url(assertion.response.signature)
                }
            };

            const clockResp = await fetch('/api/biometric_clock.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(clockPayload)
            });

            if (slowTimer) {
                clearTimeout(slowTimer);
                slowTimer = null;
            }

            const clockResult = await clockResp.json();
            if (clockResult.status !== 'success' && clockResult.status !== 'warning') {
                // Auto-clear stale cached device credential if server no longer recognizes it
                if (clockResult && typeof clockResult.message === 'string' && /unrecognized|register your fingerprint/i.test(clockResult.message)) {
                    try { localStorage.removeItem('tds_bio_cred_id'); localStorage.removeItem('tds_bio_cred_staff'); } catch(_) {}
                }
                throw new Error(clockResult.message || 'Clocking rejected by server.');
            }

            return clockResult;
        } finally {
            if (slowTimer) clearTimeout(slowTimer);
            isClockingInFlight = false;
        }
    }

    // Auto pre-warm ONLY on authenticated pages (never fire wasted auth calls or GPS prompts on login page!)
    if (typeof window !== 'undefined') {
        const isLoginPage = /(^\/$|index\.php$)/i.test(window.location.pathname || '/');
        const warmUpAll = () => {
            isSupported();
            if (isLoginPage) return;
            warmupGps();
            // Skip BOTH auth_options & register_options prefetch if device credential is already cached locally (zero wasted network calls!)
            let hasLocalCred = false;
            try { hasLocalCred = Boolean(localStorage.getItem('tds_bio_cred_id')); } catch (_) {}
            if (!hasLocalCred) {
                prefetchAuth();
                prefetchRegister();
            }
        };

        setTimeout(warmUpAll, 80);

        if (!isLoginPage) {
            // Keep challenge warm only when local credential isn't cached yet
            setInterval(() => {
                let hasLocalCred = false;
                try { hasLocalCred = Boolean(localStorage.getItem('tds_bio_cred_id')); } catch (_) {}
                if (!hasLocalCred) prefetchAuth();
            }, 90000);
        }

        // Immediate GPS/support refresh when user re-focuses tab or app
        window.addEventListener('focus', warmUpAll);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') warmUpAll();
        });
    }

    return {
        isSupported,
        getStatus,
        register,
        clock,
        prefetchAuth,
        prefetchRegister,
        warmupGps,
        base64UrlToBuffer,
        bufferToBase64Url
    };
})();
window.TDSBiometric = TDSBiometric;
