/*
 * The wake word's detector ("Okay Nabu", microphone_controller.js), in a module worker of its own: the library's loader
 * builds functions with `new Function`, which the page's CSP never allows; this script is served without a CSP (an
 * asset: App\Security\NotAnAsset), so the worker runs under its own response's policy, not the page's.
 *
 * No static import: a worker has no import map, and AssetMapper leaves relative imports unversioned (the page's import
 * map resolves them). The controller hands over the versioned URL of TeaVM's runtime instead, and load() does what the
 * package's micro-wakeword.js wrapper does (whose own relative import a worker could not resolve either).
 *
 * Fed 10 ms frames of 16 kHz audio by the capture worklet (MessagePort). Modes, set by the controller:
 *   wake  the wake word model listens; on detection it posts "wake" and switches to vad by itself (no frame lost
 *         while the page starts recording);
 *   vad   the voice activity model watches the request: "end" after SILENCE_MS of silence following speech, or
 *         NO_SPEECH_MS without any (the recording is then cancelled); then off;
 *   off   frames are dropped.
 * Nothing leaves the browser: audio only goes from the worklet to here.
 */

// The manifest's 0.97 is tuned for English voices: French ones missed the word too often.
const WAKE_CUTOFF = 0.9;
const VAD_CUTOFF = 0.5;
// The VAD lags about 0.7 s behind the sound: the tail of "Okay Nabu" would read as the request.
const GRACE_MS = 800;
const SILENCE_MS = 1500;
const NO_SPEECH_MS = 5000;
const FRAME_MS = 10;

let wake = null;
let vad = null;
let mode = 'off';
let frames = 0;
let silent = 0;
let spoke = false;

function setMode(next) {
    mode = next;
    frames = 0;
    silent = 0;
    spoke = false;
    wake?.reset();
    vad?.reset();
}

function process(frame) {
    if ('wake' === mode) {
        if (wake.process(frame)) {
            setMode('vad');
            self.postMessage({ type: 'wake' });
        }

        return;
    }
    if ('vad' !== mode) {
        return;
    }
    frames++;
    // process() reports only on frames completing a model input: the averaged probability says whether it is speech.
    vad.process(frame);
    if (frames * FRAME_MS <= GRACE_MS) {
        return;
    }
    if (vad.getProbability() >= VAD_CUTOFF) {
        spoke = true;
        silent = 0;
    } else {
        silent++;
    }
    if (spoke && silent * FRAME_MS >= SILENCE_MS) {
        setMode('off');
        self.postMessage({ type: 'end', reason: 'silence' });
    } else if (!spoke && frames * FRAME_MS >= NO_SPEECH_MS) {
        setMode('off');
        self.postMessage({ type: 'end', reason: 'no-speech' });
    }
}

async function bytes(url) {
    const response = await fetch(url);
    if (!response.ok) {
        throw new Error(`${url}: HTTP ${response.status}`);
    }

    return response.arrayBuffer();
}

async function model({ manifest, model: weights }) {
    const [text, buffer] = await Promise.all([bytes(manifest), bytes(weights)]);

    return [new TextDecoder().decode(text), new Int8Array(buffer)];
}

async function load({ runtime, wasm, wakeWord, voice }) {
    const [{ load: loadModule }, module, wakeModel, vadModel] = await Promise.all([import(runtime), bytes(wasm), model(wakeWord), model(voice)]);
    // As micro-wakeword.js does: passing the bytes keeps the loader away from its Node.js file reading.
    const { WakeWordDetector } = (await loadModule(module)).exports;
    // The third argument is the probability cutoff (NaN would keep the manifest's).
    wake = WakeWordDetector.create(...wakeModel, WAKE_CUTOFF);
    vad = WakeWordDetector.create(...vadModel, VAD_CUTOFF);
}

self.addEventListener('message', async ({ data }) => {
    if ('init' === data.type) {
        try {
            await load(data);
        } catch (error) {
            // An older browser (WebAssembly GC and exnref are needed) or a file that did not load.
            self.postMessage({ type: 'error', message: String(error?.message ?? error) });

            return;
        }
        data.port.onmessage = ({ data: frame }) => process(frame);
        self.postMessage({ type: 'ready' });
    } else if ('mode' === data.type) {
        setMode(data.mode);
    }
});
