import { computed, onBeforeUnmount, onMounted, ref, unref, watch } from 'vue';
import { Scanner, beep, buzz } from './camera';
import { existingFor, localDate, localTime, resolveScan } from './resolve';
import {
    addScan,
    deleteRoster,
    deleteTestScans,
    getRoster,
    listRosters,
    retryFailed,
    saveRoster,
    scansFor,
} from './store';
import { SyncError, csrfToken, downloadRoster, syncPending } from './sync';

/**
 * Everything an attendance station does, minus how it looks.
 *
 * There are two stations — the signed-in staff scanner and the public one
 * opened from a scan link — and they differ only in chrome and in how the
 * device proves itself. The parts that are genuinely hard are the parts they
 * share: writing a scan to IndexedDB before it is ever rendered, draining the
 * queue without losing rows, keeping a camera and a roster in step. Those are
 * here, once, so a fix to any of them cannot land on one door and miss the
 * other.
 *
 * The composable owns state and lifecycle; the pages own layout and wording.
 */
export function useScanStation({
    syncUrl,
    /*
     * Where to admit a walk-in, or null on a station that may not.
     *
     * The public door gets null and therefore gets no walk-in affordance at
     * all. That is the authority boundary in one argument: admitting enrols a
     * person and, on a paid run, issues a promissory note in their name, and
     * an unauthenticated volunteer link must never do either. The server
     * refuses it independently — this only keeps the offer off a screen that
     * could not act on it.
     */
    walkInUrl = null,
    // Training id to its roster address, so a manual sync can refresh the list.
    rosterUrlFor = null,
    grant = null,
    storageKey = 'csc-tims-scanner:last-training',
    // A reopened tablet should land back on the training it was scanning. The
    // public station opts out: it is pinned to one training by its link, and
    // reopening a *different* link must never restore the previous one's roster.
    restoreLast = true,
    /*
     * Whether scans recorded here are rehearsals.
     *
     * A ref on the staff scanner, where a super administrator turns it on and
     * off; a fixed value on the public station, where it belongs to the link
     * and the phone gets no say. Either way it is stamped onto each scan as it
     * is recorded, so a scan's nature cannot be changed afterwards by toggling
     * the station.
     */
    testMode = false,
} = {}) {
    /* ---------------------------------------------------------------------- */
    /* State                                                                   */
    /* ---------------------------------------------------------------------- */

    const roster = ref(null);
    const scans = ref([]);
    const storedRosters = ref([]);

    const video = ref(null);
    const scanner = ref(null);
    const cameraState = ref('idle'); // idle | starting | running | denied | unsupported
    const cameraError = ref(null);
    const torchOn = ref(false);
    const hasTorch = ref(false);

    const verdict = ref(null);
    let verdictTimer = null;

    const admitting = ref(false);

    /**
     * Whether the device's last roster is still being pulled out of IndexedDB.
     *
     * True from mount until the initial `refreshStoredRosters`/`activate` pair
     * settles. A page that renders its "no roster yet, pick one to download"
     * screen the instant `roster` is null shows that screen for one visible
     * frame on every reopen of a station that already has a roster on it —
     * IndexedDB is asynchronous, so `roster` starts null no matter how quickly
     * it is about to be filled in. Callers gate that screen on this flag
     * instead of on `!roster` alone.
     */
    const restoring = ref(true);

    const online = ref(navigator.onLine);
    const syncState = ref('idle'); // idle | syncing | error
    const syncMessage = ref(null);
    const lastSyncedAt = ref(null);
    const downloading = ref(null);

    /**
     * Raised when the server refuses the device's credential.
     *
     * Surfaced as its own flag rather than folded into `syncState` because the
     * two demand different things of the operator: a sync error means try
     * again, this means prove yourself again — and the queue must be visibly
     * intact while they do.
     */
    const credentialExpired = ref(false);

    let syncTimer = null;

    // Held as state so a tablet left open overnight moves on to the next day.
    const date = ref(localDate());
    const refreshDate = () => (date.value = localDate());

    /* ---------------------------------------------------------------------- */
    /* Derived                                                                 */
    /* ---------------------------------------------------------------------- */

    const pendingCount = computed(() => scans.value.filter((scan) => scan.state === 'pending').length);
    const failedCount = computed(() => scans.value.filter((scan) => scan.state === 'failed').length);
    const syncedCount = computed(() => scans.value.filter((scan) => scan.state === 'synced').length);

    /**
     * The scans that decide whether somebody is already marked.
     *
     * Rehearsals stay on the device after test mode ends. Counted at a live
     * door, one would read as "already recorded" and the arrival would be lost.
     */
    const countedScans = computed(() =>
        unref(testMode) ? scans.value : scans.value.filter((scan) => !scan.dry_run)
    );

    /**
     * How many of today's participants are accounted for.
     *
     * Counted against today specifically, not the whole training: on day three
     * of a run, "142 of 160" has to mean today's hall, not the sum of every day.
     */
    const today = computed(() => {
        if (!roster.value) {
            return null;
        }

        const running = roster.value.training.days.find((day) => day.date === date.value) ?? null;

        // A practice station stands in on day 1 when the training is not
        // running, so the roster panel, the "x of y marked" count and marking
        // by hand all stay usable during a rehearsal. Live stations get null,
        // which is what disables all three.
        if (running === null && unref(testMode)) {
            return roster.value.training.days[0] ?? null;
        }

        return running;
    });

    const markedToday = computed(() => {
        if (!roster.value || !today.value) {
            return 0;
        }

        const day = today.value.day;

        return roster.value.participants.filter((participant) =>
            existingFor(participant, countedScans.value, day)
        ).length;
    });

    /**
     * The roster as a checklist, for the manual fallback.
     *
     * A creased badge, a cracked phone screen, a participant who left their code
     * at the hotel — a station with no way to mark someone by hand sends them to
     * the back of a queue that has no answer for them.
     */
    function rosterRows(term = '') {
        if (!roster.value) {
            return [];
        }

        const day = today.value?.day ?? null;
        const needle = term.trim().toLowerCase();

        return roster.value.participants
            .map((participant) => {
                const existing = day === null ? null : existingFor(participant, countedScans.value, day);

                return {
                    ...participant,
                    marked: Boolean(existing),
                    time_in: existing?.time_in ?? null,
                    status_label: existing?.status_label ?? null,
                };
            })
            .filter(
                (row) =>
                    !needle ||
                    row.name.toLowerCase().includes(needle) ||
                    (row.organization ?? '').toLowerCase().includes(needle)
            );
    }

    /** Most recent first — the operator only ever looks at the last few. */
    const activity = computed(() =>
        [...scans.value].sort((a, b) => b.scanned_at.localeCompare(a.scanned_at))
    );

    const syncLabel = computed(() => {
        if (credentialExpired.value) {
            return 'Not authorised';
        }

        if (syncState.value === 'syncing') {
            return 'Syncing…';
        }

        if (failedCount.value > 0) {
            return `${failedCount.value} failed`;
        }

        if (pendingCount.value > 0) {
            return `${pendingCount.value} pending`;
        }

        return online.value ? 'All synced' : 'Offline — nothing pending';
    });

    const syncTone = computed(() => {
        if (syncState.value === 'error' || failedCount.value > 0 || credentialExpired.value) {
            return 'danger';
        }

        if (syncState.value === 'syncing') {
            return 'info';
        }

        return pendingCount.value > 0 ? 'warning' : 'success';
    });

    /* ---------------------------------------------------------------------- */
    /* Roster management                                                       */
    /* ---------------------------------------------------------------------- */

    async function refreshStoredRosters() {
        storedRosters.value = await listRosters();
    }

    /**
     * Download a roster and make it the active one.
     *
     * Safe to repeat: re-downloading mid-session is how a station picks up
     * check-ins recorded elsewhere, and the local queue is untouched by it.
     */
    async function download({ id, roster_url: rosterUrl }) {
        downloading.value = id;
        syncMessage.value = null;

        try {
            /*
             * A refresh mid-session asks only for what changed.
             *
             * The first download of a training is necessarily whole. Every one
             * after it is a station catching up on walk-ins admitted at the
             * desk and people marked by the door across the hall, and on a
             * thousand-seat event re-sending the entire roster to learn about
             * three of them is the thing that actually falls over. The server
             * decides: it answers a `since` it cannot read with a full bundle,
             * and the reply says which it sent.
             */
            /*
             * Which held bundle this refresh is catching up on.
             *
             * The staff scanner passes a training id, which is the storage key,
             * so the lookup is direct. The public station passes its link
             * token — not a key, and it is not told the training id up front —
             * but it is pinned to exactly one training by that link, so its
             * active roster is by definition the one being refreshed. That
             * fallback is gated on `restoreLast` being off, which is the flag
             * that already means "pinned station": on the staff scanner it
             * would be wrong, because there `download()` is routinely called
             * for a training other than the active one, and merging across two
             * trainings is the one mistake here that would be hard to see.
             */
            const held =
                (await getRoster(id)) ??
                (restoreLast ? null : await getRoster(roster.value?.training_id));

            const bundle = mergeRoster(
                held,
                await downloadRoster(rosterUrl, {
                    grant: unref(grant),
                    since: held?.downloaded_at ?? null,
                })
            );

            // The public station is handed a roster for one training and is not
            // told its id up front, so the bundle is the authority on it.
            const trainingId = bundle.training?.id ?? id;

            await saveRoster(trainingId, bundle);
            await refreshStoredRosters();
            await activate(trainingId);

            syncState.value = 'idle';
            credentialExpired.value = false;
            syncMessage.value = `${bundle.participants.length} participants ready for offline scanning.`;

            return true;
        } catch (error) {
            syncState.value = 'error';
            credentialExpired.value = error instanceof SyncError && error.requiresSignIn;
            syncMessage.value =
                error instanceof SyncError
                    ? error.message
                    : 'Could not reach the server. Connect to a network and try again.';

            return false;
        } finally {
            downloading.value = null;
        }
    }

    async function activate(trainingId) {
        const bundle = await getRoster(trainingId);

        if (!bundle) {
            return;
        }

        roster.value = bundle;
        scans.value = await scansFor(trainingId);
        localStorage.setItem(storageKey, String(trainingId));
    }

    /**
     * Finish with a training and clear it off the device.
     *
     * A roster carries the identities of everyone in the hall, so it should not
     * outlive the session — but deleting it while scans are still queued would
     * destroy attendance that exists nowhere else, which is why callers guard
     * this behind a pending check.
     */
    async function release() {
        if (!roster.value) {
            return;
        }

        await deleteRoster(roster.value.training_id);
        await refreshStoredRosters();

        roster.value = null;
        scans.value = [];
        localStorage.removeItem(storageKey);

        stopCamera();
    }

    /* ---------------------------------------------------------------------- */
    /* Scanning                                                                */
    /* ---------------------------------------------------------------------- */

    async function startCamera() {
        if (!Scanner.isSupported()) {
            cameraState.value = 'unsupported';
            cameraError.value =
                'This browser cannot open a camera. A camera needs a secure (https) connection — or use the roster to mark participants by hand.';

            return;
        }

        cameraState.value = 'starting';
        cameraError.value = null;

        scanner.value = new Scanner({
            video: video.value,
            onResult: handleScan,
            onError: () => {},
        });

        const starting = scanner.value;

        try {
            await starting.start();

            // Stopped while the permission prompt was open: let the camera go.
            if (scanner.value !== starting) {
                starting.stop();

                return;
            }

            cameraState.value = 'running';
            hasTorch.value = starting.hasTorch();
        } catch (error) {
            starting.stop();

            if (scanner.value !== starting) {
                return;
            }

            cameraState.value = 'denied';
            cameraError.value =
                error?.name === 'NotAllowedError'
                    ? 'Camera access was blocked. Allow it in the browser’s site settings, then try again.'
                    : 'No camera could be opened on this device.';
        }
    }

    function stopCamera() {
        scanner.value?.stop();
        scanner.value = null;
        cameraState.value = 'idle';
        torchOn.value = false;
    }

    async function toggleTorch() {
        const applied = await scanner.value?.setTorch(!torchOn.value);

        if (applied) {
            torchOn.value = !torchOn.value;
        }
    }

    /**
     * One decoded code, end to end.
     *
     * The order is the point: decide, *write to IndexedDB*, then render. A
     * device that dies between the beep and the paint has still recorded the
     * arrival, and that is the guarantee the operator is relying on when they
     * wave someone through.
     */
    async function handleScan(text) {
        if (!roster.value) {
            return;
        }

        const result = await resolveScan(text, roster.value, countedScans.value, {
            practice: unref(testMode),
            canAdmit: Boolean(walkInUrl),
        });

        if (result.verdict === 'success') {
            const at = result.at ?? new Date();
            const record = await addScan({
                client_id: clientId(),
                training_id: roster.value.training_id,
                registration_id: result.participant.registration_id,
                training_day: result.day,
                name: result.participant.name,
                status: result.status,
                time_in: localTime(at),
                scanned_at: at.toISOString(),
                dry_run: unref(testMode),
            });

            scans.value = [...scans.value, record];

            // Straight away when there is a network, so the common case never
            // accumulates a queue at all; harmless when there is not.
            if (online.value) {
                void sync({ quiet: true });
            }
        }

        show(result);
    }

    function show(result) {
        verdict.value = result;

        beep(result.verdict);
        buzz(result.verdict);

        clearTimeout(verdictTimer);

        /*
         * A verdict the operator has to *act* on does not time out.
         *
         * Every other outcome here is information — checked in, already
         * marked, wrong day — and clearing it keeps the next person from
         * reading somebody else's name. A walk-in offer is a button, and a
         * button that vanishes six seconds after it appears is one an operator
         * reaches for and misses while a queue watches. It goes when the next
         * scan replaces it.
         */
        if (result.admittable) {
            return;
        }

        // Long enough to read across a badge table, short enough that the next
        // person is not left looking at somebody else's name.
        verdictTimer = setTimeout(
            () => (verdict.value = null),
            result.verdict === 'success' ? 3500 : 6000
        );
    }

    /**
     * Admit the walk-in the last scan could not place.
     *
     * The one action on this station that needs a network, and it says so
     * rather than queueing. Everything else here is safe to defer because it
     * only records something about a person already on the roster; this decides
     * whether they are on it. A queued admission would leave an operator
     * believing somebody had a seat while the request sat in IndexedDB, and the
     * participant finding out otherwise at the certificate.
     *
     * On success the returned roster row is appended locally, so the same badge
     * is recognised offline from the next scan onward without re-downloading
     * the whole bundle.
     */
    async function admitWalkIn(token) {
        if (!walkInUrl || !roster.value || !token || admitting.value) {
            return false;
        }

        if (!online.value) {
            show({
                verdict: 'unknown',
                token,
                admittable: true,
                message: 'Admitting a walk-in needs a network. Move to where there is signal and try again.',
            });

            return false;
        }

        admitting.value = true;

        try {
            const response = await fetch(walkInUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({ training_id: roster.value.training_id, token }),
            });

            const payload = await response.json().catch(() => ({}));

            if (!response.ok) {
                show({
                    verdict: 'refused',
                    message:
                        payload.errors?.walk_in?.[0] ??
                        payload.errors?.registration?.[0] ??
                        payload.message ??
                        `The server refused the admission (${response.status}).`,
                });

                return false;
            }

            roster.value = {
                ...roster.value,
                participants: [...roster.value.participants, payload.participant],
            };

            await saveRoster(roster.value.training_id, roster.value);

            show({
                verdict: payload.checked_in ? 'walk-in' : 'walk-in-pending',
                participant: payload.participant,
                message: payload.message,
                overCapacity: payload.over_capacity,
                overBy: payload.over_by,
            });

            return true;
        } catch {
            show({
                verdict: 'refused',
                message: 'Could not reach the server. The participant has not been admitted.',
            });

            return false;
        } finally {
            admitting.value = false;
        }
    }

    /** Mark someone from the roster list, when their code cannot be read. */
    async function markByHand(participant) {
        if (!roster.value || !today.value) {
            return;
        }

        const at = new Date();
        const record = await addScan({
            client_id: clientId(),
            training_id: roster.value.training_id,
            registration_id: participant.registration_id,
            training_day: today.value.day,
            name: participant.name,
            status: 'present',
            time_in: localTime(at),
            scanned_at: at.toISOString(),
            by_hand: true,
            dry_run: unref(testMode),
        });

        scans.value = [...scans.value, record];

        if (online.value) {
            void sync({ quiet: true });
        }
    }

    function clientId() {
        return crypto.randomUUID
            ? crypto.randomUUID()
            : `${Date.now()}-${Math.random().toString(36).slice(2, 12)}`;
    }

    /* ---------------------------------------------------------------------- */
    /* Sync                                                                    */
    /* ---------------------------------------------------------------------- */

    /**
     * Push the queue.
     *
     * `quiet` is for the automatic runs that happen after every scan: they must
     * not paint an error banner over a busy door when the wifi drops for ten
     * seconds. The manual button is never quiet, because someone pressed it and
     * is owed an answer.
     */
    async function sync({ quiet = false } = {}) {
        if (syncState.value === 'syncing' || !roster.value) {
            return;
        }

        syncState.value = 'syncing';

        if (!quiet) {
            syncMessage.value = null;
        }

        try {
            const summary = await syncPending(unref(syncUrl), {
                trainingId: roster.value.training_id,
                grant: unref(grant),
            });

            scans.value = await scansFor(roster.value.training_id);
            syncState.value = 'idle';
            credentialExpired.value = false;
            lastSyncedAt.value = new Date();

            if (!quiet) {
                syncMessage.value =
                    summary.sent === 0
                        ? 'Nothing was waiting — everything is already on the server.'
                        : `${summary.synced} recorded, ${summary.duplicate} already present, ${summary.rejected} refused.`;

                // Pressed by hand, it also fetches: somebody who has just paid
                // at the desk is not on this device's list until it does.
                const sent = syncMessage.value;
                const id = roster.value.training_id;
                const url = rosterUrlFor?.(id);

                if (url && (await download({ id, roster_url: url }))) {
                    syncMessage.value = `${sent} The participant list is up to date.`;
                }
            }
        } catch (error) {
            syncState.value = 'error';

            // Always raised, even on a quiet run: a dead credential will not
            // fix itself, and silently retrying every minute would let a device
            // accumulate a day of scans that can never be sent.
            if (error instanceof SyncError && error.requiresSignIn) {
                credentialExpired.value = true;
            }

            if (!quiet) {
                syncMessage.value =
                    error instanceof SyncError
                        ? error.message
                        : 'Could not reach the server. Your scans are safe on this device and will be sent when a connection returns.';
            }
        }
    }

    /** Whether this station is currently rehearsing. */
    const testing = computed(() => Boolean(unref(testMode)));

    /** How many rehearsal scans this device is holding. */
    const testedCount = computed(() => scans.value.filter((scan) => scan.dry_run).length);

    /** Wipe the rehearsal off the device; the server never held any of it. */
    async function clearTestScans() {
        if (!roster.value) {
            return;
        }

        await deleteTestScans(roster.value.training_id);
        scans.value = await scansFor(roster.value.training_id);
        syncMessage.value = 'Test scans cleared. Nothing was ever recorded on the server.';
    }

    async function retry() {
        if (!roster.value) {
            return;
        }

        await retryFailed(roster.value.training_id);
        scans.value = await scansFor(roster.value.training_id);

        await sync();
    }

    /* ---------------------------------------------------------------------- */
    /* Lifecycle                                                               */
    /* ---------------------------------------------------------------------- */

    function handleOnline() {
        online.value = true;

        // The whole reason the queue exists — a returning connection drains it
        // without anyone having to notice that it came back.
        void sync({ quiet: true });
    }

    function handleOffline() {
        online.value = false;
    }

    onMounted(async () => {
        try {
            await refreshStoredRosters();

            if (restoreLast) {
                const last = localStorage.getItem(storageKey);

                if (last) {
                    await activate(Number(last));
                }
            }
        } finally {
            restoring.value = false;
        }

        window.addEventListener('online', handleOnline);
        window.addEventListener('offline', handleOffline);
        document.addEventListener('visibilitychange', refreshDate);

        // A slow safety net under the `online` event, which some Android
        // browsers fire late or not at all after a screen lock.
        syncTimer = setInterval(() => {
            refreshDate();

            if (online.value && pendingCount.value > 0 && !credentialExpired.value) {
                void sync({ quiet: true });
            }
        }, 60000);

        // Registered from here rather than app.js: the stations are the only
        // pages that need to survive with the network unplugged, and a worker
        // installed for the whole app would cache pages nobody asked to keep.
        if ('serviceWorker' in navigator && import.meta.env.PROD) {
            navigator.serviceWorker.register('/scanner-sw.js').catch(() => {
                // Offline shell caching is an enhancement; the scan queue works
                // without it as long as the tab stays open.
            });
        }
    });

    onBeforeUnmount(() => {
        window.removeEventListener('online', handleOnline);
        window.removeEventListener('offline', handleOffline);
        document.removeEventListener('visibilitychange', refreshDate);
        clearInterval(syncTimer);
        clearTimeout(verdictTimer);
        stopCamera();
    });

    // Switching training mid-session must not leave a camera pointed at a
    // roster it no longer knows about.
    watch(
        () => roster.value?.training_id,
        () => scanner.value?.forget()
    );

    // The viewfinder leaves the page on "Switch event" and when the code is
    // asked for again. A camera left running would have no picture to read.
    watch(video, (element) => {
        if (!element) {
            stopCamera();
        }
    });

    return {
        // state
        roster,
        scans,
        storedRosters,
        video,
        cameraState,
        cameraError,
        torchOn,
        hasTorch,
        verdict,
        admitting,
        online,
        syncState,
        syncMessage,
        lastSyncedAt,
        downloading,
        credentialExpired,
        restoring,
        // derived
        pendingCount,
        failedCount,
        syncedCount,
        today,
        markedToday,
        activity,
        syncLabel,
        syncTone,
        rosterRows,
        testing,
        testedCount,
        clearTestScans,
        // actions
        refreshStoredRosters,
        download,
        activate,
        release,
        startCamera,
        stopCamera,
        toggleTorch,
        markByHand,
        admitWalkIn,
        sync,
        retry,
    };
}

/**
 * Fold a freshly fetched bundle into the one the device already holds.
 *
 * A full bundle replaces outright — that is what "full" means, and it is also
 * the only correct answer when there is nothing held to merge into.
 *
 * A delta merges three ways, and all three are needed:
 *
 *  - rows that came back *replace* their held counterpart by registration id,
 *    which is what makes the server's >= overlap free: re-sending a row the
 *    device already has costs one object assignment;
 *  - rows that did not come back are *kept*, because a delta says nothing
 *    about what has not changed;
 *  - ids in `removed` are *dropped*, because that is the one thing absence
 *    cannot express — without it a cancelled registration would go on being
 *    scannable at a door for the rest of the session.
 *
 * The `training` block is taken from the reply rather than merged, so a run
 * switched to accept walk-ins mid-morning reaches the station on its next
 * refresh.
 */
export function mergeRoster(held, incoming) {
    if (!held || !incoming.partial) {
        return incoming;
    }

    const removed = new Set(incoming.removed ?? []);
    const byId = new Map(
        held.participants
            .filter((participant) => !removed.has(participant.registration_id))
            .map((participant) => [participant.registration_id, participant])
    );

    incoming.participants.forEach((participant) => {
        if (!removed.has(participant.registration_id)) {
            byId.set(participant.registration_id, participant);
        }
    });

    return {
        ...held,
        ...incoming,
        participants: [...byId.values()],
    };
}

/**
 * Shared presentation tables.

 *
 * Kept beside the composable because the verdict vocabulary is part of the
 * station's contract, not a per-page styling choice: "duplicate" must look the
 * same on both doors or an operator moving between them will misread it.
 */
export const verdictStyles = {
    /*
     * Titles say what happened to the *record*, not what happened to the scan.
     *
     * "Checked in" and "Not on this roster" described the station's own state
     * of mind; a facilitator with a queue needs the outcome — was this person
     * counted or not. Every one of these is paired with an icon and rendered
     * beside a written detail line, so none of them relies on its colour.
     */
    success: { fill: 'bg-success', icon: 'check-circle', title: 'Attendance recorded' },
    duplicate: { fill: 'bg-warning', icon: 'clock', title: 'Already recorded' },
    'off-day': { fill: 'bg-danger', icon: 'warning', title: 'Not running today' },
    unknown: { fill: 'bg-danger', icon: 'warning', title: 'Participant not found' },
    unpaid: { fill: 'bg-warning', icon: 'clock', title: 'Registered — fee due' },
    invalid: { fill: 'bg-danger', icon: 'close', title: 'Invalid QR code' },
    /*
     * Walk-ins read as success because that is what they are: the person is in
     * the room and on the register. The pending variant is warning rather than
     * danger on purpose — nothing failed, the cashier has simply not been paid
     * yet, and colouring it as an error sends the operator hunting a problem
     * that does not exist.
     */
    'walk-in': { fill: 'bg-success', icon: 'check-circle', title: 'Walk-in admitted' },
    'walk-in-pending': { fill: 'bg-warning', icon: 'clock', title: 'Enrolled — fee due' },
    refused: { fill: 'bg-danger', icon: 'warning', title: 'Not admitted' },
};

/*
 * The sync dot.
 *
 * `info` is the brand blue rather than white now that the station's chrome is
 * light — on the old dark ground a white dot was the only thing that read as
 * "working", and on white it read as nothing at all.
 */
export const toneDots = {
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-danger',
    info: 'bg-csc-blue',
};
