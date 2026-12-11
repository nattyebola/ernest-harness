import { Controller } from '@hotwired/stimulus';
import { setTooltip } from '../bootstrap/tooltips.js';

/*
 * Reads a bubble's answer aloud, chunk by chunk (chat/_listen.html.twig):
 * the server cuts the answer into chunks of whole sentences (SpokenText) and synthesizes each one the first time it is
 * asked (chat_speech); the next chunk is fetched while the current one plays, so they follow each other without a
 * gap. No built-in way chains <audio> elements: hence this controller.
 *
 * One player for the whole page (module scope): starting a bubble stops the other one, and a Live re-render, which
 * replaces the button (data-skip-morph), does not cut the reading; the new button shows it again on connect.
 *
 * Usage, a bubble: <button data-controller="speech" data-action="speech#toggle" data-speech-url-value=".../speech/0?v=…"
 *   data-speech-count-value="3" data-speech-turn-value="…" data-speech-autoplay-value="false"
 *   data-speech-listen-value="Listen" data-speech-stop-value="Stop" data-speech-failed-value="Could not read it">
 * A running turn (Turn component): <span hidden data-controller="speech" data-speech-turn-value="…"
 *   data-speech-running-value="true">, so that its bubble, once over, is read without a click when the account wants
 *   it (autoplay), and never a bubble found already over when the page loads.
 */

/** Turns seen running on this page. */
const running = new Set();
/** The bubbles' controllers on the page, to show which one is reading. */
const controllers = new Set();
const audio = new Audio();
/** The reading in progress: {turn, url, count, index, urls: Map<index, Promise<objectURL>>, state}, or null. */
let current = null;
let failedTimer = null;

function render() {
    controllers.forEach((controller) => controller.show(current && current.turn === controller.turnValue ? current.state : 'idle'));
    // The microphone stops listening for its wake word meanwhile: the speaker could wake it (microphone_controller.js).
    document.dispatchEvent(new CustomEvent('speech:change', { detail: { reading: null !== current && 'failed' !== current.state } }));
}

function stop() {
    clearTimeout(failedTimer);
    audio.pause();
    audio.removeAttribute('src');
    if (current) {
        current.urls.forEach((url) => url.then((objectUrl) => URL.revokeObjectURL(objectUrl), () => {}));
    }
    current = null;
    render();
}

function chunk(reading, index) {
    if (!reading.urls.has(index)) {
        // ".../speech/0?v=…": the chunk's index replaces 0, the version (voice, language) stays.
        const url = reading.url.replace(/\/0(?=\?|$)/, `/${index}`);
        reading.urls.set(index, fetch(url, { credentials: 'same-origin' }).then((response) => {
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            return response.blob();
        }).then((blob) => URL.createObjectURL(blob)));
    }

    return reading.urls.get(index);
}

function fail(reading) {
    if (reading !== current) {
        return;
    }
    audio.pause();
    reading.state = 'failed';
    render();
    // Says so for a moment, then the button is ready again.
    failedTimer = setTimeout(stop, 3000);
}

async function play(reading, index) {
    reading.index = index;
    let src;
    try {
        src = await chunk(reading, index);
    } catch {
        fail(reading);

        return;
    }
    // Stopped, or another bubble started, while it was fetched.
    if (reading !== current) {
        return;
    }
    audio.src = src;
    try {
        await audio.play();
    } catch (error) {
        // A browser refusing to play without a gesture (autoplay): quietly back to the button.
        if ('NotAllowedError' === error?.name) {
            stop();
        } else {
            fail(reading);
        }

        return;
    }
    reading.state = 'playing';
    render();
    if (index + 1 < reading.count) {
        // Fetched ahead (synthesized by the server meanwhile); an error shows when its turn comes.
        chunk(reading, index + 1).catch(() => {});
    }
}

function start(controller) {
    stop();
    current = { turn: controller.turnValue, url: controller.urlValue, count: controller.countValue, index: 0, urls: new Map(), state: 'loading' };
    render();
    play(current, 0);
}

audio.addEventListener('ended', () => {
    if (current && current.index + 1 < current.count) {
        play(current, current.index + 1);
    } else {
        stop();
    }
});
// Another page: the reading stops with the conversation it belongs to, and the turns seen running are forgotten. A
// turn left while running, then over when its conversation is shown again, was read without a click. turbo:visit, not
// turbo:before-visit: Back and Forward fire only the former.
document.addEventListener('turbo:visit', () => {
    running.clear();
    stop();
});

export default class extends Controller {
    static values = {
        url: String,
        count: Number,
        turn: String,
        running: Boolean,
        autoplay: Boolean,
        listen: String,
        stop: String,
        failed: String,
    };

    connect() {
        if (this.runningValue) {
            running.add(this.turnValue);

            return;
        }
        controllers.add(this);
        this.show(current && current.turn === this.turnValue ? current.state : 'idle');
        // The turn ran on this page and just ended: read it without a click if the account wants it.
        if (this.autoplayValue && running.delete(this.turnValue)) {
            start(this);
        }
    }

    disconnect() {
        controllers.delete(this);
    }

    toggle(event) {
        event.preventDefault();
        if (current && current.turn === this.turnValue) {
            stop();
        } else {
            start(this);
        }
    }

    /** idle, loading (the first chunk is being synthesized), playing, failed. */
    show(state) {
        const label = { idle: this.listenValue, failed: this.failedValue }[state] ?? this.stopValue;
        this.element.classList.toggle('loading', 'loading' === state);
        this.element.classList.toggle('playing', 'playing' === state);
        this.element.classList.toggle('failed', 'failed' === state);
        // The name says what a touch does ("Stop reading"): no aria-pressed on top of it ("Stop reading, pressed").
        setTooltip(this.element, label);
        this.element.setAttribute('aria-label', label);
        // A failure is said aloud too: the focus is often elsewhere when it comes (a reading started without a click).
        const status = this.element.nextElementSibling;
        const said = 'failed' === state ? this.failedValue : '';
        if (status?.matches('[role="status"]') && status.textContent !== said) {
            status.textContent = said;
        }
    }
}
