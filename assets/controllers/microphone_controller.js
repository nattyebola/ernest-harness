import { Controller } from '@hotwired/stimulus';
import { setTooltip } from '../bootstrap/tooltips.js';

/*
 * The composer's microphone (chat/_microphone.html.twig): one touch starts
 * recording, a second one stops it; the audio goes to chat_transcription, whose text is written into the text area,
 * then sent right away when the account wants it (sendValue) and no turn runs (busyValue). No built-in way records the
 * microphone: hence this controller (MediaRecorder).
 *
 * The transcription's ModelCall id goes into the form's hidden "transcriptions" field: sent with the message, it brings
 * the cost to the turn, under its bubble, and tells the page that the question was spoken (answers read aloud
 * "after a question asked into the microphone").
 *
 * One recording for the whole page (module scope): a Live re-render of the composer (a turn ending) does not cut it,
 * the controller shows it again on connect. Escape cancels a recording (captured before the Stop shortcut, which then
 * leaves the turn alone); recording stops by itself after MAX_SECONDS (the providers' limit is about a minute).
 * Nothing is kept: the audio lives in memory until it is sent.
 *
 * Wake word: a long press (pointer or Enter/Space held) turns on listening for "Okay Nabu",
 * another one turns it off. Detection runs in the browser only (assets/microphone/: an AudioWorklet feeds a module
 * worker running microWakeWord's WebAssembly models); on "Okay Nabu" the recording starts on the same microphone and
 * stops by itself after a silence (or is cancelled when nobody speaks), then goes through the same transcription.
 * Listening pauses while a turn runs, while an answer is read aloud (speech_controller.js: the speaker could wake it)
 * and while the tab is hidden; it survives Turbo visits between conversations, and stops on a page without a composer.
 */

const MAX_SECONDS = 60;
const LONG_PRESS_MS = 600;
// Plenty for speech, and said rather than left to the browser, whose default can go over what TranscriptionController
// accepts (MAX_BYTES, 1 MB): a minute is then about 480 KB everywhere.
const BITS_PER_SECOND = 64_000;
// What the browser records, in this order: webm/opus (Chrome, Firefox), mp4/aac (Safari), ogg.
const TYPES = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus'];

/** The recording in progress: {recorder, stream, shared, handsFree, chunks, started, timer, cancelled, empty}, or null. */
let recording = null;
/**
 * idle, starting (asking for the microphone: the browser may be showing its permission prompt), recording,
 * transcribing, or a message shown for a moment (empty, denied, failed).
 */
let state = 'idle';
let message = '';
let messageTimer = null;
/** The composer's controller on the page (one composer). */
let active = null;
/** Listening for the wake word: {ready, listening, stream, context, node, worker}, or null. */
let wake = null;
/** An answer is being read aloud (speech_controller.js). */
let reading = false;

function show(newState, text = '') {
    clearTimeout(messageTimer);
    state = newState;
    message = text;
    active?.render();
    if ('message' === newState) {
        // Says so for a moment, then the button is ready again.
        messageTimer = setTimeout(() => show('idle'), 4000);
    }
    updateWake();
}

function release() {
    clearInterval(recording?.timer);
    // The wake word's microphone stays open: it listens again once the question is sent.
    if (!recording?.shared) {
        recording?.stream.getTracks().forEach((track) => track.stop());
    }
    recording = null;
}

function elapsed() {
    const seconds = recording ? Math.floor((Date.now() - recording.started) / 1000) : 0;

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

/**
 * Listens for the wake word when nothing else is going on, pauses otherwise. During a recording the audio keeps
 * flowing (the worker watches for its end), and listening starts again with a fresh detector once it is over.
 */
function updateWake() {
    if (!wake?.ready || 'starting' === state || 'recording' === state || 'transcribing' === state) {
        return;
    }
    const listening = !document.hidden && !reading && null !== active && !active.busyValue;
    if (listening === wake.listening) {
        return;
    }
    wake.listening = listening;
    if (listening) {
        wake.context.resume();
        wake.worker.postMessage({ type: 'mode', mode: 'wake' });
    } else {
        wake.worker.postMessage({ type: 'mode', mode: 'off' });
        wake.context.suspend();
    }
    active?.render();
}

function stopWake() {
    if (!wake) {
        return;
    }
    wake.worker?.terminate();
    wake.node?.disconnect();
    wake.context?.close();
    wake.stream?.getTracks().forEach((track) => track.stop());
    wake = null;
    active?.render();
}

function onWorkerMessage({ data }) {
    if ('wake' === data.type) {
        if (wake?.listening && active && ('idle' === state || 'message' === state)) {
            // The worker already watches for the end of the question.
            wake.listening = false;
            active.record({ stream: wake.stream, handsFree: true });
        } else {
            wake?.worker.postMessage({ type: 'mode', mode: wake.listening ? 'wake' : 'off' });
        }
    } else if ('end' === data.type && recording?.handsFree && 'recording' === recording.recorder.state) {
        if ('no-speech' === data.reason) {
            recording.cancelled = true;
            recording.empty = true;
        }
        recording.recorder.stop();
    }
}

/** Whether this browser can record (no secure context, e.g. plain http from another device: no microphone at all). */
const AVAILABLE = Boolean(navigator.mediaDevices?.getUserMedia && window.MediaRecorder);

// app.css shows the button only under this flag on <html>, which neither Turbo nor Live replace. Not the button's hidden
// attribute: after Back (a page from Turbo's cache), the next Live re-render put the server's attribute back.
if (AVAILABLE) {
    document.documentElement.dataset.microphone = 'available';
}

/** Counts the pages opened: a microphone granted after the page it was asked on is released (record()). */
let visits = 0;

// Another page: a recording in progress is dropped, and the microphone released. turbo:visit, not turbo:before-visit:
// Back and Forward fire only the former (a recording kept going, then sent from the next page's composer).
document.addEventListener('turbo:visit', () => {
    visits += 1;
    if (recording) {
        recording.cancelled = true;
        recording.recorder.stop();
    }
});
// A page without a composer: the wake word stops listening (the microphone is released). After the task, once the new
// page's controllers have connected.
document.addEventListener('turbo:load', () => setTimeout(() => {
    if (!active) {
        stopWake();
    }
}));
document.addEventListener('visibilitychange', updateWake);
document.addEventListener('speech:change', (event) => {
    reading = event.detail.reading;
    updateWake();
});

export default class extends Controller {
    static targets = ['button', 'badge', 'status', 'time', 'text', 'calls', 'connector', 'hint'];

    static values = {
        url: String,
        send: Boolean,
        conversation: String,
        busy: Boolean,
        wait: String,
        wake: Object,
        start: String,
        stop: String,
        recording: String,
        transcribing: String,
        empty: String,
        denied: String,
        failed: String,
        wakeHint: String,
        wakeHintOff: String,
        wakeListening: String,
        wakeOff: String,
        wakeUnsupported: String,
    };

    connect() {
        // No microphone without a secure context (plain http from another device): no button at all (app.css).
        if (!AVAILABLE) {
            return;
        }
        active = this;
        this.render();
        updateWake();
    }

    disconnect() {
        clearTimeout(this.pressTimer);
        clearTimeout(this.keyTimer);
        if (active === this) {
            active = null;
            updateWake();
        }
    }

    busyValueChanged() {
        if (active === this) {
            updateWake();
        }
    }

    toggle(event) {
        event.preventDefault();
        // The click that ends a long press.
        if (this.longPressed) {
            this.longPressed = false;

            return;
        }
        if ('recording' === state) {
            recording.recorder.stop();
        } else if ('idle' === state || 'message' === state) {
            // Not while starting: a second touch during the permission prompt would open a second microphone.
            this.record();
        }
    }

    // Long press with a pointer: the click that follows is ignored (toggle()).
    press(event) {
        this.longPressed = false;
        if (0 !== event.button) {
            return;
        }
        clearTimeout(this.pressTimer);
        this.pressTimer = setTimeout(() => {
            this.longPressed = true;
            this.toggleWake();
        }, LONG_PRESS_MS);
    }

    unpress() {
        clearTimeout(this.pressTimer);
    }

    // A long touch opens no context menu on the button.
    menu(event) {
        event.preventDefault();
    }

    // Enter or Space held: a long press from the keyboard; released sooner, a touch. Both keys are handled here (a held
    // Enter would click again and again).
    keydown(event) {
        if ('Enter' !== event.key && ' ' !== event.key) {
            return;
        }
        event.preventDefault();
        if (event.repeat || this.keyTimer) {
            return;
        }
        this.keyTimer = setTimeout(() => {
            this.keyTimer = null;
            this.toggleWake();
        }, LONG_PRESS_MS);
    }

    keyup(event) {
        if ('Enter' !== event.key && ' ' !== event.key) {
            return;
        }
        event.preventDefault();
        if (this.keyTimer) {
            clearTimeout(this.keyTimer);
            this.keyTimer = null;
            this.longPressed = false;
            this.toggle(event);
        }
    }

    cancel(event) {
        if ('Escape' !== event.key || 'recording' !== state) {
            return;
        }
        event.preventDefault();
        recording.cancelled = true;
        recording.recorder.stop();
    }

    toggleWake() {
        // Not during a recording (it may use the wake word's microphone), nor while listening starts.
        if (('idle' !== state && 'message' !== state) || (wake && !wake.ready)) {
            return;
        }
        if (wake) {
            stopWake();
            show('message', this.wakeOffValue);
        } else {
            this.startWake();
        }
    }

    async startWake() {
        const urls = this.wakeValue;
        const starting = { ready: false, listening: false };
        wake = starting;
        show('starting');
        try {
            starting.stream = await navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
            });
        } catch {
            wake = null;
            show('message', this.deniedValue);

            return;
        }
        try {
            starting.context = new AudioContext();
            await starting.context.audioWorklet.addModule(urls.worklet);
            starting.node = new AudioWorkletNode(starting.context, 'capture-processor');
            // No connection to the speakers: nothing is played back.
            starting.context.createMediaStreamSource(starting.stream).connect(starting.node);
            const channel = new MessageChannel();
            starting.node.port.postMessage({ port: channel.port1 }, [channel.port1]);
            starting.worker = new Worker(urls.worker, { type: 'module' });
            await new Promise((resolve, reject) => {
                starting.worker.onmessage = ({ data }) => ('ready' === data.type ? resolve() : reject(new Error(data.message)));
                starting.worker.onerror = (error) => reject(new Error(error.message));
                starting.worker.postMessage({
                    type: 'init',
                    runtime: urls.runtime,
                    wasm: urls.wasm,
                    wakeWord: urls.wakeWord,
                    voice: urls.voice,
                    port: channel.port2,
                }, [channel.port2]);
            });
        } catch {
            wake = starting;
            stopWake();
            show('message', this.wakeUnsupportedValue);

            return;
        }
        // Turned off or left meanwhile (another page without a composer).
        if (wake !== starting) {
            wake = starting;
            stopWake();

            return;
        }
        starting.worker.onmessage = onWorkerMessage;
        starting.worker.onerror = null;
        starting.ready = true;
        show('idle');
    }

    async record({ stream = null, handsFree = false } = {}) {
        show('starting');
        const visit = visits;
        const shared = null !== stream;
        if (!shared) {
            try {
                stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            } catch {
                show('message', this.deniedValue);

                return;
            }
            // Another page was opened meanwhile: release the microphone at once, nothing was asked there.
            if (visit !== visits || !active) {
                stream.getTracks().forEach((track) => track.stop());
                show('idle');

                return;
            }
            // A touch while listening for the wake word: no detection during this recording.
            if (wake?.ready && wake.listening) {
                wake.listening = false;
                wake.worker.postMessage({ type: 'mode', mode: 'off' });
            }
        }
        const type = TYPES.find((candidate) => MediaRecorder.isTypeSupported(candidate));
        const recorder = new MediaRecorder(stream, { audioBitsPerSecond: BITS_PER_SECOND, ...(type ? { mimeType: type } : {}) });
        recording = { recorder, stream, shared, handsFree, chunks: [], started: Date.now(), timer: null, cancelled: false, empty: false };
        recorder.addEventListener('dataavailable', (event) => recording?.chunks.push(event.data));
        recorder.addEventListener('stop', () => {
            const { chunks, cancelled, empty } = recording;
            release();
            // Nobody spoke after "Okay Nabu": said so, nothing is sent.
            if (empty && active) {
                show('message', active.emptyValue);

                return;
            }
            // No composer on the page any more: nothing to write the text into, the button is ready again.
            if (cancelled || 0 === chunks.length || !active) {
                show('idle');

                return;
            }
            active.transcribe(new Blob(chunks, { type: recorder.mimeType || type || 'audio/webm' }));
        });
        recording.timer = setInterval(() => {
            // Once: the "stop" event comes a moment later, and an older Safari throws on a second stop().
            if ('recording' === recorder.state && Date.now() - recording.started >= MAX_SECONDS * 1000) {
                recorder.stop();
            }
            active?.render();
        }, 250);
        recorder.start();
        show('recording');
    }

    async transcribe(blob) {
        show('transcribing');
        // The page the question was asked on: if another one opens meanwhile, the text is dropped, never written (and
        // sent) into another conversation's composer.
        const visit = visits;
        const body = new FormData();
        body.append('audio', blob, `question.${blob.type.includes('mp4') ? 'mp4' : (blob.type.includes('ogg') ? 'ogg' : 'webm')}`);
        if (this.conversationValue) {
            body.append('conversation', this.conversationValue);
        } else if (this.hasConnectorTarget) {
            body.append('connector', this.connectorTarget.value);
        }
        let answer;
        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { 'X-Microphone': '1', Accept: 'application/json' },
            });
            answer = await response.json();
            if (!response.ok) {
                show('message', answer.error || this.failedValue);

                return;
            }
        } catch {
            show('message', this.failedValue);

            return;
        }
        if (visit !== visits) {
            show('idle');

            return;
        }
        // The composer may have been re-rendered meanwhile (same page): write into the one on the page now.
        (active ?? this).write(answer);
    }

    write({ text, call }) {
        if (!text) {
            show('message', this.emptyValue);

            return;
        }
        const area = this.textTarget;
        area.value = area.value.trim() ? `${area.value.trimEnd()} ${text}` : text;
        // Live reads the fields on "input" (data-model); the action then sends them.
        area.dispatchEvent(new Event('input', { bubbles: true }));
        if (call && this.hasCallsTarget) {
            this.callsTarget.value = this.callsTarget.value ? `${this.callsTarget.value},${call}` : String(call);
            this.callsTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }
        // A turn runs: the question stays in the text area, said so, to be sent once it ends.
        const waiting = this.sendValue && this.busyValue;
        show(waiting ? 'message' : 'idle', waiting ? this.waitValue : '');
        if (this.sendValue && !waiting) {
            area.form.requestSubmit();
        } else {
            area.focus();
        }
    }

    render() {
        const button = this.buttonTarget;
        const recordingNow = 'recording' === state;
        const waiting = Boolean(wake?.ready && wake.listening) && 'idle' === state;
        // Bootstrap's own danger pair while recording (text and background chosen together by the theme).
        button.classList.toggle('recording', recordingNow);
        button.classList.toggle('btn-danger', recordingNow);
        button.classList.toggle('btn-quiet', !recordingNow);
        // Listening for the wake word, even paused (a turn running): a steady ring, never the recording's pulse.
        button.classList.toggle('listening', Boolean(wake?.ready) && !recordingNow);
        // aria-disabled, not disabled: the button keeps the keyboard focus; toggle() ignores it meanwhile.
        button.setAttribute('aria-disabled', String('starting' === state || 'transcribing' === state));
        // Its name says what a touch does ("Stop recording"): no aria-pressed on top of it, which would read
        // "Stop recording, pressed". What a long press does is its description (hint), in the tooltip too.
        const label = recordingNow ? this.stopValue : this.startValue;
        const hint = wake ? this.wakeHintOffValue : this.wakeHintValue;
        setTooltip(button, `${label} · ${hint}`);
        button.setAttribute('aria-label', label);
        if (this.hasHintTarget && this.hintTarget.textContent !== hint) {
            this.hintTarget.textContent = hint;
        }
        const status = { recording: this.recordingValue, transcribing: this.transcribingValue, message }[state]
            ?? (waiting ? this.wakeListeningValue : '');
        // Only when it changes: writing the same text again would announce it again.
        if (this.statusTarget.textContent !== status) {
            this.statusTarget.textContent = status;
        }
        this.timeTarget.textContent = recordingNow ? elapsed() : '';
        this.badgeTarget.classList.toggle('active', '' !== status);
        this.badgeTarget.classList.toggle('recording', recordingNow);
    }
}
