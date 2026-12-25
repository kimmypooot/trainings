/**
 * The public services of TRAINS as swimlane process maps.
 *
 * One band per actor, a phase strip across the top, numbered steps on a grid
 * of columns, and arrows between them — the layout the office's process maps
 * for its Director were drawn in, brought into the help guides so participants
 * and every staff role can see who acts on each step. AppProcessMap draws
 * them; this module only says what is in them and where it sits.
 *
 * Each step is written once and used twice: as a box on the map and as a row
 * in the "step by step" table beneath it, so the two cannot disagree.
 *
 * A map that names a status, a screen or a rule is describing the application,
 * and the application can move under it. The words here follow the labels
 * the screens actually carry (For Verification, Paid, Returned; My Payments,
 * Requests, Physical OR). When one of those changes, this file changes with
 * it — a guide naming a button that does not exist is worse than none.
 *
 * Geometry: column c sits at x = COL0 + COL_W·c, lane l is a band LANE_H tall
 * under the phase strip. Routes are `h` (straight across), `v` (straight up or
 * down), `hv` (across, then into the box from above or below) and `vh` (up or
 * down, then into the box from the side); a few carry a hand-written `path`.
 * processMaps.test.js checks that no box overlaps another and no arrow runs
 * through a box it does not belong to — the mistakes a grid like this makes
 * silently.
 */

export const GRID = {
    COL0: 235,
    COL_W: 160,
    NODE_W: 136,
    NODE_H: 56,
    DIAMOND_W: 104,
    DIAMOND_H: 68,
    PHASE_H: 34,
    LANE_H: 140,
    LABEL_W: 150,
    WIDTH: 1280,
};

export const columnX = (c) => GRID.COL0 + GRID.COL_W * c;
export const laneTop = (l) => GRID.PHASE_H + GRID.LANE_H * l;

/** The box a node occupies, centred on its grid cell. */
export function boxOf(node) {
    const diamond = node.kind === 'diamond';
    const w = diamond ? GRID.DIAMOND_W : GRID.NODE_W;
    const h = diamond ? GRID.DIAMOND_H : GRID.NODE_H;
    const cx = columnX(node.c);
    const cy = laneTop(node.l) + GRID.LANE_H / 2;

    return { cx, cy, w, h, left: cx - w / 2, right: cx + w / 2, top: cy - h / 2, bottom: cy + h / 2 };
}

/**
 * An edge as a list of points, plus where its label goes.
 *
 * @returns {{ points: number[][], label: number[] }}
 */
export function routeOf(map, edge) {
    if (edge.path) {
        return edge.path({ x: columnX, top: laneTop, grid: GRID });
    }

    const a = boxOf(map.nodes[edge.from]);
    const b = boxOf(map.nodes[edge.to]);
    const sx = Math.sign(b.cx - a.cx);
    const sy = Math.sign(b.cy - a.cy);

    switch (edge.route) {
        case 'h': {
            const x1 = a.cx + (sx * a.w) / 2;
            const x2 = b.cx - (sx * b.w) / 2;

            return { points: [[x1, a.cy], [x2, b.cy]], label: [(x1 + x2) / 2 - 12, a.cy - 10] };
        }
        case 'v': {
            const y1 = a.cy + (sy * a.h) / 2;
            const y2 = b.cy - (sy * b.h) / 2;

            return { points: [[a.cx, y1], [b.cx, y2]], label: [a.cx + 8, (y1 + y2) / 2 + 4] };
        }
        case 'vh': {
            const y1 = a.cy + (sy * a.h) / 2;
            const x2 = b.cx - (sx * b.w) / 2;

            return { points: [[a.cx, y1], [a.cx, b.cy], [x2, b.cy]], label: [(a.cx + x2) / 2, b.cy - 10] };
        }
        default: {
            // hv
            const x1 = a.cx + (sx * a.w) / 2;
            const y2 = b.cy - (sy * b.h) / 2;

            return { points: [[x1, a.cy], [b.cx, a.cy], [b.cx, y2]], label: [b.cx + 8, (a.cy + y2) / 2 + 4] };
        }
    }
}

export const pathOf = (points) => points.map(([x, y], i) => `${i ? 'L' : 'M'}${x},${y}`).join(' ');

/**
 * Every map, worded for this deployment.
 *
 * `office.region` is the region this office serves, read from the shared
 * `office` prop rather than written here — the presentation layer may not
 * name the office (OfficeIdentityTest), and a deployment for another region
 * should say its own.
 */
export function processMaps(office = {}) {
    const region = office.region || 'this region';

    return {
        account: {
            title: 'Participant registration',
            summary: 'Creating an account, completing the profile and verifying the email address.',
            phases: [['SIGN UP', 0, 1], ['PROFILE', 2, 3], ['VERIFY', 4, 5], ['READY', 6, 6]],
            lanes: [
                { name: ['Participant'], role: ['Anyone with an', 'email address'] },
                { name: ['TRAINS'], role: ['Automatic checks', 'and notices'] },
            ],
            nodes: {
                p1: { c: 0, l: 0, n: 1, lines: ['Opens Register', 'on the website'],
                    what: 'Opens Register on the TRAINS website, enters an email address and a password, and accepts the Privacy Policy and Terms of Service.',
                    control: 'The address must not already have an account. The password needs at least 8 characters with letters and numbers. Consent is required.' },
                g: { c: 1, l: 0, kind: 'dash', lines: ['Or signs up', 'with Google'],
                    what: 'Alternatively, signs up with a Google account instead of a password.',
                    control: 'If Google has already confirmed the same address, step 6 is skipped.' },
                s1: { c: 1, l: 1, kind: 'system', n: 2, lines: ['Creates account;', 'opens the profile'],
                    what: 'Creates the account, signs the person in and opens the profile form.',
                    control: 'Until the profile is complete, nothing else for participants opens.' },
                p2: { c: 2, l: 0, n: 3, lines: ['Completes the', 'profile form'],
                    what: 'Fills in name, birth date, sex, civil status, mobile number, address, employer, position, salary grade, employment status and any food restrictions.',
                    control: 'Required fields are checked. The employer is picked from the agency list, or typed if it is not on it.' },
                s2: { c: 3, l: 1, kind: 'system', n: 4, lines: ['Sets sector and', 'Field Office'],
                    what: 'Fills in the sector and Field Office from the agency chosen.',
                    control: 'This decides which Field Office looks after the participant.' },
                s3: { c: 4, l: 1, kind: 'system', n: 5, lines: ['Emails a', 'verification link'],
                    what: 'Sends a verification link to the address used to sign up.',
                    control: 'Sent once the profile is complete.' },
                p3: { c: 5, l: 0, n: 6, lines: ['Opens the link', 'in the email'],
                    what: 'Clicks the link in the email.',
                    control: 'Until it is opened, the participant cannot register for trainings.' },
                s4: { c: 6, l: 1, kind: 'ok', n: 7, lines: ['Account ready to', 'register'],
                    what: 'The account is ready: trainings can be browsed and joined, and payments and certificates appear here.',
                    control: '' },
            },
            edges: [
                { from: 'p1', to: 's1', route: 'vh' },
                { from: 's1', to: 'p2', route: 'hv' },
                { from: 'g', to: 'p2', route: 'h', dash: true },
                { from: 'p2', to: 's2', route: 'hv' },
                { from: 's2', to: 's3', route: 'h' },
                { from: 's3', to: 'p3', route: 'hv' },
                { from: 'p3', to: 's4', route: 'hv', kind: 'ok' },
            ],
        },

        registration: {
            title: 'Registering for a training',
            summary: 'Joining a training, the checks TRAINS makes, and what confirms the slot.',
            phases: [['FIND', 0, 1], ['CHECKS', 2, 3], ['HOLD', 4, 4], ['CONFIRM', 5, 6]],
            lanes: [
                { name: ['Participant'], role: ['Has a verified', 'account'] },
                { name: ['TRAINS'], role: ['Automatic checks', 'and notices'] },
                { name: ['Field Office /', 'Admin (HRD)'], role: ['Own jurisdiction'] },
            ],
            nodes: {
                p1: { c: 0, l: 0, n: 1, lines: ['Browses trainings;', 'opens one'],
                    what: 'Finds a published training on Browse Trainings or the Calendar and opens it.',
                    control: 'Only published trainings are listed.' },
                p2: { c: 1, l: 0, n: 2, lines: ['Clicks Register;', 'fills the form'],
                    what: 'Says who pays (personally or the agency) and whether a certificate is needed. A supervisory course may also ask for proof of supervisory function.',
                    control: 'Who pays decides whose name the official receipt is issued in.' },
                d1: { c: 2, l: 1, kind: 'diamond', n: 3, lines: ['Allowed?'],
                    what: 'Checks that registration is open, the training is not full, the participant is not already registered, and they may take a supervisory course.',
                    control: 'Two people can never both take the last slot.' },
                b1: { c: 2, l: 0, kind: 'bad', lines: ['Refused, with', 'the reason'],
                    what: 'Told why: not open yet, closed, full, already registered, or not eligible.',
                    control: 'Nothing is recorded.' },
                d2: { c: 3, l: 1, kind: 'diamond', n: 4, lines: ['Fee?'],
                    what: 'Checks whether this participant has a fee to pay.', control: '' },
                a1: { c: 3, l: 0, kind: 'ok', lines: ['Approved at once', '(no fee to pay)'], status: 'Approved',
                    what: 'With no fee to pay, on a free training or for a CSC employee, the registration is approved immediately.',
                    control: 'HRD can still cancel it from the roster, with a reason.' },
                s1: { c: 4, l: 1, kind: 'system', n: 5, lines: ['Pending; slot', 'held for them'], status: 'Pending',
                    what: 'On a paid training the slot is reserved as soon as they register.',
                    control: 'The fee appears on My Payments.' },
                h1: { c: 4, l: 2, n: 6, lines: ['Reviews', 'supervisory proof'],
                    what: 'On a supervisory course, the Field Office or HRD accepts or rejects the attached proof.',
                    control: 'A rejected document can be replaced by the participant.' },
                p3: { c: 5, l: 0, n: 7, lines: ['Pays and sends', 'proof of payment'],
                    what: 'Pays the fee and sends proof of payment — see the payment process.', control: '' },
                h2: { c: 5, l: 2, kind: 'dash', lines: ['May waitlist', 'or reject'],
                    what: 'HRD may waitlist or reject a reserved slot on the roster.',
                    control: 'Rejecting needs a reason. Both free the slot.' },
                s2: { c: 6, l: 1, kind: 'ok', n: 8, lines: ['Fee paid: slot', 'confirmed'], status: 'Approved',
                    what: 'When the fee is marked Paid, the registration is approved automatically and the participant is emailed.',
                    control: 'A waitlisted, rejected or cancelled registration is not approved by a payment.' },
            },
            edges: [
                { from: 'p1', to: 'p2', route: 'h' },
                { from: 'p2', to: 'd1', route: 'vh' },
                { from: 'd1', to: 'b1', route: 'v', kind: 'bad', label: 'No' },
                { from: 'd1', to: 'd2', route: 'h', kind: 'ok', label: 'Yes' },
                { from: 'd2', to: 'a1', route: 'v', kind: 'ok', label: 'Free' },
                { from: 'd2', to: 's1', route: 'h', label: 'Paid' },
                { from: 's1', to: 'h1', route: 'v', label: 'supervisory only' },
                { from: 's1', to: 'p3', route: 'hv' },
                { from: 's1', to: 'h2', route: 'hv', dash: true },
                { from: 'p3', to: 's2', route: 'hv', kind: 'ok' },
            ],
        },

        payment: {
            title: 'Proof of payment',
            summary: 'From the participant’s upload to an official receipt, a confirmed slot and a certificate.',
            phases: [['PAY', 0, 1], ['SUBMIT', 2, 2], ['REVIEW', 3, 4], ['OUTCOME', 5, 6]],
            lanes: [
                { name: ['Participant'], role: ['Pays and uploads'] },
                { name: ['TRAINS'], role: ['Automatic checks', 'and notices'] },
                { name: ['Field Office'], role: ['Focal person,', 'own jurisdiction'] },
                { name: ['Admin (HRD)'], role: ['Process owner'] },
            ],
            nodes: {
                p1: { c: 0, l: 0, n: 1, lines: ['Registers for a', 'paid training'],
                    what: 'Registers for a training that carries a fee.',
                    control: 'Only a registration that still holds a slot is asked to pay.' },
                s2: { c: 0, l: 1, kind: 'system', n: 2, lines: ['Lists fee owed', '+ CSC account'],
                    what: 'Lists the fee on My Payments with the CSC account to pay into.',
                    control: 'The account details come from the payment settings, which only HRD can change.' },
                hb: { c: 0, l: 3, kind: 'dash', lines: ['Sets the bank', 'account shown'],
                    what: 'HRD keeps the bank account participants are told to pay into.', control: '' },
                p3: { c: 1, l: 0, n: 3, lines: ['Pays the fee', '(bank or online)'],
                    what: 'Pays by online transfer, LDDAP-ADA, deposit slip, cash, check or promissory note.',
                    control: 'A promissory note is offered only where the training accepts one.' },
                p4: { c: 2, l: 0, n: 4, lines: ['Uploads proof', 'and details'],
                    what: 'Enters the amount, method and payment date, and attaches the proof.',
                    control: 'PDF, JPG or PNG up to 5 MB. Bank-settled methods must attach proof. Files are stored privately.' },
                s5: { c: 2, l: 1, kind: 'system', n: 5, lines: ['Checks upload;', 'queues for review'], status: 'For Verification',
                    what: 'Records the payment as For Verification. It appears on the training’s roster and in the Payments count.',
                    control: 'Refuses a second submission while one is waiting, and a payment on a fee already paid.' },
                f6: { c: 3, l: 2, n: 6, lines: ['Opens roster,', 'views the proof'],
                    what: 'Opens the training’s roster, filters Payment to For Verification, and clicks View proof.',
                    control: 'A Field Office sees only participants within its own jurisdiction.' },
                hx: { c: 3, l: 3, kind: 'dash', lines: ['Payment exports', 'and revenue'],
                    what: 'HRD monitors payments through the exports and revenue reports.', control: '' },
                d7: { c: 4, l: 2, kind: 'diamond', n: 7, lines: ['Proof', 'valid?'],
                    what: 'Checks the proof against the amount, date and bank record.',
                    control: 'Two people cannot decide the same payment.' },
                r8a: { c: 4, l: 1, kind: 'bad', lines: ['Emails the', 'return reason'], status: 'Returned',
                    what: 'If returned, the participant is emailed the reason.',
                    control: 'A payment cannot be returned without a reason.' },
                r8b: { c: 4, l: 0, kind: 'bad', lines: ['Corrects and', 'resubmits'],
                    what: 'The participant corrects the details or file and sends it again; it returns to step 5.',
                    control: 'Only a returned payment can be edited.' },
                f7: { c: 5, l: 2, kind: 'ok', n: 8, lines: ['Marks as paid;', 'OR no. and date'], status: 'Paid',
                    what: 'Clicks Update status, chooses Paid and enters the official receipt number and date. A group paid under one LDDAP or OR can be recorded in one step.',
                    control: 'OR number and date are required (not for a promissory note). One OR may cover several participants.' },
                s8: { c: 5, l: 1, kind: 'ok', n: 9, lines: ['Approves slot;', 'emails participant'],
                    what: 'Approves the reserved slot automatically and emails the participant.',
                    control: 'Who marked it paid, when and the OR number go into the audit trail.' },
                p9: { c: 5, l: 0, kind: 'ok', n: 10, lines: ['Gets confirmation;', 'slot is confirmed'],
                    what: 'Sees Paid with the OR number on My Payments.',
                    control: 'A refund or a mailed official receipt can be requested from here.' },
                h10: { c: 6, l: 3, n: 11, lines: ['Releases', 'certificates'],
                    what: 'HRD releases certificates after the training. Online ones are issued automatically once the evaluations are in.',
                    control: 'The fee must actually be paid; a promissory note admits the participant but does not earn a certificate.' },
                p11: { c: 6, l: 0, kind: 'ok', n: 12, lines: ['Downloads', 'certificate'],
                    what: 'Downloads the certificate from Certificates.',
                    control: 'Anyone can check it by its QR code.' },
            },
            edges: [
                { from: 'p1', to: 's2', route: 'v' },
                { from: 'hb', to: 's2', route: 'v', dash: true, label: 'account details' },
                { from: 's2', to: 'p3', route: 'hv' },
                { from: 'p3', to: 'p4', route: 'h' },
                { from: 'p4', to: 's5', route: 'v' },
                { from: 's5', to: 'f6', route: 'hv', label: 'no email' },
                { from: 'hx', to: 'f6', route: 'v', dash: true, label: 'monitors' },
                { from: 'f6', to: 'd7', route: 'h' },
                { from: 'd7', to: 'f7', route: 'h', kind: 'ok', label: 'Paid' },
                { from: 'd7', to: 'r8a', route: 'v', kind: 'bad', label: 'Return' },
                { from: 'r8a', to: 'r8b', route: 'v', kind: 'bad' },
                {
                    // Back round to step 5: under the participant row and across.
                    from: 'r8b', to: 's5', kind: 'bad', dash: true, label: 'resubmitted',
                    path: ({ x, top, grid }) => {
                        const below = top(0) + grid.LANE_H / 2 + grid.NODE_H / 2;
                        const gutter = top(1) - 8;
                        const s5Top = top(1) + grid.LANE_H / 2 - grid.NODE_H / 2;

                        return {
                            points: [[x(4) - 40, below], [x(4) - 40, gutter], [x(2) + 40, gutter], [x(2) + 40, s5Top]],
                            label: [x(2) + 52, gutter - 6],
                        };
                    },
                },
                { from: 'f7', to: 's8', route: 'v', kind: 'ok' },
                { from: 's8', to: 'p9', route: 'v', kind: 'ok' },
                { from: 'h10', to: 'p11', route: 'v', label: 'after the training' },
            ],
        },

        'training-request': {
            title: 'Request for training',
            summary: 'An agency asking the Commission to conduct a training for its own people.',
            phases: [['REQUEST', 0, 1], ['REVIEW', 2, 2], ['CONFIRM', 3, 4], ['CLOSE', 5, 6]],
            lanes: [
                { name: ['Agency'], role: ['Requesting office,', 'through its account'] },
                { name: ['TRAINS'], role: ['Automatic records', 'and notices'] },
                { name: ['Admin (HRD)'], role: ['Process owner'] },
            ],
            nodes: {
                a1: { c: 0, l: 0, n: 1, lines: ['Files request +', 'Letter of Request'], status: 'Pending',
                    what: 'On Agency Requests, enters the training title, proposed dates and venue, expected participants, and attaches the Letter of Request.',
                    control: 'The Letter of Request is required. The request gets a reference code.' },
                t1: { c: 0, l: 1, kind: 'system', n: 2, lines: ['Adds to Agency', 'Requests queue'],
                    what: 'The request appears on HRD’s Agency Requests screen.', control: 'Logged in the audit trail.' },
                h1: { c: 1, l: 2, n: 3, lines: ['Takes ownership;', 'notes the ORD'], status: 'Under HRD Review',
                    what: 'An HRD staff member takes the request and records that the Office of the Regional Director has been told.',
                    control: 'One assignee at a time.' },
                h2: { c: 2, l: 2, n: 4, lines: ['Sends requirements', '+ blank form'], status: 'Requirements Sent',
                    what: 'Uploads the HRD Response Letter and a blank Confirmation Form, and lists what the agency must provide.',
                    control: 'The agency is emailed.' },
                ay: { c: 2, l: 0, kind: 'bad', lines: ['Withdraws', '(while open)'], status: 'Cancelled',
                    what: 'The agency may withdraw the request, giving a reason.', control: 'Possible while the request is still open.' },
                a2: { c: 3, l: 0, n: 5, lines: ['Returns signed', 'confirmation'], status: 'Confirmed',
                    what: 'Uploads the signed Confirmation Form with the dates and venue as agreed.',
                    control: 'Only once the requirements have been sent.' },
                a3: { c: 4, l: 0, kind: 'dash', lines: ['Training is', 'conducted'],
                    what: 'The training takes place on the agreed dates.', control: '' },
                hx: { c: 4, l: 2, kind: 'bad', lines: ['Declines at any', 'open stage'], status: 'Rejected',
                    what: 'HRD uploads a Rejection Letter with the reason.', control: 'A reason is required. The agency is emailed.' },
                a4: { c: 5, l: 0, n: 6, lines: ['Uploads closing', 'documents'],
                    what: 'Certificate of Actual Duties Rendered, signed Attendance Sheet, Participant List and Proof of Payment.',
                    control: 'Partial uploads are kept; the set is complete only when all four are in.' },
                h3: { c: 6, l: 2, kind: 'ok', n: 7, lines: ['Verifies payment;', 'completed'], status: 'Completed',
                    what: 'Checks the agency’s proof of payment, which closes the request.',
                    control: 'Only HRD can complete a request. The agency is emailed.' },
            },
            edges: [
                { from: 'a1', to: 't1', route: 'v' },
                { from: 't1', to: 'h1', route: 'hv' },
                { from: 'h1', to: 'h2', route: 'h' },
                { from: 'h2', to: 'a2', route: 'hv', label: 'emailed' },
                { from: 'a2', to: 'a3', route: 'h' },
                { from: 'a3', to: 'a4', route: 'h' },
                { from: 'a4', to: 'h3', route: 'hv', kind: 'ok' },
            ],
        },

        'physical-or': {
            title: 'Physical official receipt',
            summary: `Mailing the printed official receipt to a participant outside ${region}.`,
            phases: [['REQUEST', 0, 1], ['VERIFY FEE', 2, 3], ['SHIP', 4, 5], ['DELIVER', 6, 6]],
            lanes: [
                { name: ['Participant'], role: ['Outside', region] },
                { name: ['TRAINS'], role: ['Automatic checks', 'and notices'] },
                { name: ['Admin (HRD)'], role: ['Process owner'] },
            ],
            nodes: {
                p1: { c: 0, l: 0, n: 1, lines: ['Requests the OR', 'to be mailed'], status: 'Request Submitted',
                    what: 'On My Payments, beside a payment marked Paid, asks for the printed official receipt to be mailed.',
                    control: `Offered only to a participant whose profile region is outside ${region}, and only for a payment with an OR number.` },
                p2: { c: 1, l: 0, n: 2, lines: ['Pays courier fee', 'by GCash; uploads'],
                    what: 'Sends the courier fee to the GCash number shown and attaches the screenshot.',
                    control: 'The GCash number, account name and fee are set by HRD.' },
                t1: { c: 2, l: 1, kind: 'system', n: 3, lines: ['Queues it for', 'HRD to verify'], status: 'Payment Verification Pending',
                    what: 'Places the request on HRD’s Physical OR screen.', control: '' },
                pc: { c: 3, l: 0, kind: 'bad', lines: ['May cancel until', 'fee is verified'],
                    what: 'The participant may withdraw the request.', control: 'Only until the courier fee is verified.' },
                d1: { c: 3, l: 2, kind: 'diamond', n: 4, lines: ['GCash', 'valid?'],
                    what: 'HRD checks the screenshot against the GCash account.', control: 'Stages move one step at a time.' },
                b1: { c: 3, l: 1, kind: 'bad', lines: ['Declined, with', 'a reason'], status: 'Rejected / Cancelled',
                    what: 'If the payment does not match, HRD declines the request.', control: 'The participant sees the reason.' },
                h1: { c: 4, l: 2, n: 5, lines: ['Prepares the', 'physical OR'], status: 'Payment Verified → Preparing → Ready',
                    what: 'Pulls and packs the official receipt.', control: 'Every stage is logged with who moved it and when.' },
                h2: { c: 5, l: 2, n: 6, lines: ['Ships: courier +', 'tracking no.'], status: 'Shipped',
                    what: 'Hands it to the courier and enters the courier name and tracking number.',
                    control: 'Cannot be marked Shipped without both.' },
                h3: { c: 6, l: 2, kind: 'ok', n: 7, lines: ['Marks it', 'delivered'], status: 'Delivered',
                    what: 'Confirms the receipt reached the participant.', control: 'The request is closed.' },
                t2: { c: 6, l: 1, kind: 'system', n: 8, lines: ['Emails each stage;', 'shows tracker'],
                    what: 'Emails the participant at every stage and shows a tracker, with the tracking number once shipped.',
                    control: 'Shown on Official Receipts and My Payments.' },
                p3: { c: 6, l: 0, kind: 'ok', n: 9, lines: ['Receives the', 'physical OR'],
                    what: 'Receives the printed official receipt by courier.', control: '' },
            },
            edges: [
                { from: 'p1', to: 'p2', route: 'h' },
                { from: 'p2', to: 't1', route: 'hv' },
                { from: 't1', to: 'd1', route: 'vh' },
                { from: 'd1', to: 'b1', route: 'v', kind: 'bad', label: 'No' },
                { from: 'd1', to: 'h1', route: 'h', kind: 'ok', label: 'Yes' },
                { from: 'h1', to: 'h2', route: 'h' },
                { from: 'h2', to: 'h3', route: 'h' },
                { from: 'h3', to: 't2', route: 'v', kind: 'ok' },
                { from: 't2', to: 'p3', route: 'v', kind: 'ok' },
            ],
        },

        cancellation: {
            title: 'Cancellation (withdrawal)',
            summary: 'Asking to withdraw from a training, the review, and a refund if one is due.',
            phases: [['REQUEST', 0, 1], ['REVIEW', 2, 3], ['OUTCOME', 4, 5], ['REFUND', 6, 6]],
            lanes: [
                { name: ['Participant'], role: ['Can no longer', 'attend'] },
                { name: ['TRAINS'], role: ['Automatic checks', 'and notices'] },
                { name: ['Field Office /', 'Admin (HRD)'], role: ['Own jurisdiction'] },
            ],
            nodes: {
                p1: { c: 0, l: 0, n: 1, lines: ['Asks to withdraw;', 'gives a reason'], status: 'Pending Review',
                    what: 'On My Registrations, asks to withdraw from the training and says why.',
                    control: 'Only Pending, Approved or Waitlisted registrations, until the training ends. One open request at a time.' },
                t1: { c: 1, l: 1, kind: 'system', n: 2, lines: ['Holds the slot;', 'queues request'],
                    what: 'The request appears on the Requests screen of the participant’s Field Office and of HRD. The slot stays held meanwhile.',
                    control: 'A Field Office sees only its own jurisdiction’s requests.' },
                f1: { c: 2, l: 2, n: 3, lines: ['Opens Requests;', 'reads the reason'],
                    what: 'Reviews the request and the reason given.', control: '' },
                d1: { c: 3, l: 2, kind: 'diamond', n: 4, lines: ['Approve?'],
                    what: 'Approves or rejects the withdrawal, with remarks.',
                    control: 'Decided once. A Field Office cannot decide another office’s request.' },
                tb: { c: 3, l: 1, kind: 'bad', lines: ['Stays registered;', 'emailed'], status: 'Rejected',
                    what: 'If rejected, the participant stays registered and is emailed the remarks.', control: '' },
                t2: { c: 4, l: 1, kind: 'ok', n: 5, lines: ['Cancels it;', 'frees the slot'], status: 'Approved',
                    what: 'If approved, the registration becomes Cancelled and the seat is released.', control: 'Logged with the reviewer and remarks.' },
                t3: { c: 5, l: 1, kind: 'system', n: 6, lines: ['Emails the', 'decision'],
                    what: 'Emails the participant the decision and remarks.', control: '' },
                p2: { c: 6, l: 0, n: 7, lines: ['If paid: files a', 'refund request'],
                    what: 'A participant whose payment was marked Paid files a refund from My Payments, with a reason, bank details and a proof file.',
                    control: 'A refund is not automatic. The bank account number is encrypted.' },
                r1: { c: 6, l: 2, kind: 'ok', n: 8, lines: ['Refund reviewed;', 'MSD disburses'], status: 'For Review → … → Refunded',
                    what: 'Moves through For Review, Processing, Forwarded to MSD, For Release and Refunded.',
                    control: 'A refund can be rejected with a reason at any stage.' },
            },
            edges: [
                { from: 'p1', to: 't1', route: 'hv' },
                { from: 't1', to: 'f1', route: 'hv' },
                { from: 'f1', to: 'd1', route: 'h' },
                { from: 'd1', to: 'tb', route: 'v', kind: 'bad', label: 'No' },
                { from: 'd1', to: 't2', route: 'hv', kind: 'ok', label: 'Yes' },
                { from: 't2', to: 't3', route: 'h' },
                { from: 't3', to: 'p2', route: 'vh' },
                { from: 'p2', to: 'r1', route: 'v' },
            ],
        },
    };
}

/** The order the services are met in, which is the order the guides list them. */
export const PROCESS_ORDER = ['account', 'registration', 'payment', 'training-request', 'physical-or', 'cancellation'];
