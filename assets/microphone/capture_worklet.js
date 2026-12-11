/*
 * Audio thread of the wake word ("Okay Nabu", microphone_controller.js): downsamples the microphone to 16 kHz mono and
 * posts Int16 frames of 160 samples (10 ms) straight to the detector's worker, through the MessagePort the controller
 * hands over first. The detector cannot run here: its loader needs TextDecoder, which worklets lack in some browsers.
 */
const TARGET_RATE = 16000;
const FRAME_SIZE = 160;

class CaptureProcessor extends AudioWorkletProcessor {
    constructor() {
        super();
        this.step = sampleRate / TARGET_RATE;
        // Fractional read position in the current block; -1 is the last sample of the previous block.
        this.position = 0;
        this.previous = 0;
        this.frame = new Int16Array(FRAME_SIZE);
        this.filled = 0;
        this.output = null;
        this.port.onmessage = ({ data }) => {
            this.output = data.port;
        };
    }

    process(inputs) {
        const channel = inputs[0]?.[0];
        if (!channel || !this.output) {
            return true;
        }
        // Linear interpolation: enough for a 16 kHz model fed from 44.1 or 48 kHz (checked on the test clips).
        while (this.position < channel.length - 1) {
            const index = Math.floor(this.position);
            const fraction = this.position - index;
            const a = index < 0 ? this.previous : channel[index];
            const b = channel[index + 1];
            const value = a + (b - a) * fraction;
            this.frame[this.filled++] = Math.max(-32768, Math.min(32767, Math.round(value * 32767)));
            if (FRAME_SIZE === this.filled) {
                this.output.postMessage(this.frame, [this.frame.buffer]);
                this.frame = new Int16Array(FRAME_SIZE);
                this.filled = 0;
            }
            this.position += this.step;
        }
        this.position -= channel.length;
        this.previous = channel[channel.length - 1];

        return true;
    }
}

registerProcessor('capture-processor', CaptureProcessor);
