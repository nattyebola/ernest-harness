/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import * as THREE from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { CSS2DRenderer } from 'three/addons/renderers/CSS2DRenderer.js';
import { buildScene, themeColors } from '../scene/scene.js';

/*
 * Draws a ```scene block (chat/_scene.html.twig, docs/rendering.md "3D scenes") from the scene
 * the server read (`scene` value), never from the model's text.
 *
 * In the bubble the scene is a still picture: drawn once, kept as an image, its WebGL context given back right away (a
 * thread may hold many scenes; browsers keep about 16 contexts). "Play" draws it live in the bubble until "Pause".
 * Full screen (#enlarge-modal), one live drawing that turns and zooms (gestures, arrow keys, + and -, buttons), given
 * back when the modal closes.
 */
const STEP = THREE.MathUtils.degToRad(15);

export default class extends Controller {
    static targets = ['stage', 'placeholder', 'failure', 'play', 'controls', 'icons'];
    static values = { scene: Object };

    connect() {
        this.time = 0;
        this.colors = themeColors(this.element);
        this.built = buildScene(this.sceneValue, this.colors);
        this.observer = new ResizeObserver(() => this.playing || this.still());
        this.observer.observe(this.stageTarget);
    }

    disconnect() {
        this.observer?.disconnect();
        this.stop();
        this.closeFull();
        this.built?.dispose();
    }

    // The picture in the bubble, at the current time
    still() {
        const view = this.view(this.stageTarget, { keep: true });
        if (!view) {
            return;
        }
        view.draw(this.time);
        const image = new Image();
        image.alt = '';
        image.src = view.renderer.domElement.toDataURL('image/png');
        image.className = 'markdown-scene-still';
        view.canvas.replaceWith(image);
        view.release();
    }

    toggle() {
        this.playing ? this.stop() : this.start();
    }

    start() {
        const view = this.view(this.stageTarget);
        if (!view) {
            return;
        }
        this.playing = view;
        this.label(this.playTarget, 'pause');
        let last = performance.now();
        view.renderer.setAnimationLoop((now) => {
            this.time += (now - last) / 1000;
            last = now;
            view.draw(this.time);
        });
    }

    stop() {
        if (!this.playing) {
            return;
        }
        this.playing.release();
        this.playing = null;
        if (this.hasPlayTarget) {
            this.label(this.playTarget, 'play');
        }
        this.still();
    }

    /*
     * A click on the stage: Bootstrap opens #enlarge-modal (data API, after this handler); the live scene is put in its
     * body now and fills it once it is shown (its stage is observed).
     */
    enlarge() {
        const body = document.querySelector('#enlarge-modal [data-enlarge-body]');
        if (!body) {
            return;
        }
        this.closeFull();
        const full = document.createElement('div');
        full.className = 'markdown-scene-full';
        const stage = document.createElement('div');
        stage.className = 'markdown-scene-full-stage';
        stage.tabIndex = 0;
        stage.setAttribute('role', 'img');
        stage.setAttribute('aria-label', this.stageTarget.querySelector('.visually-hidden')?.textContent ?? '');
        const controls = this.controlsTarget.content.firstElementChild.cloneNode(true);
        full.append(stage, controls);
        body.replaceChildren(full);

        const view = this.view(stage, { orbit: true });
        if (!view) {
            body.replaceChildren(this.failureTarget.cloneNode(true));
            body.firstElementChild.hidden = false;

            return;
        }
        const state = { view, playing: false, time: this.time };
        this.full = state;
        let last = performance.now();
        view.renderer.setAnimationLoop((now) => {
            if (state.playing) {
                state.time += (now - last) / 1000;
            }
            last = now;
            view.orbit.update();
            view.draw(state.time);
        });

        const play = controls.querySelector('[data-move="play"]');
        controls.addEventListener('click', (event) => {
            const move = event.target.closest('[data-move]')?.dataset.move;
            if ('play' === move) {
                state.playing = !state.playing;
                this.label(play, state.playing ? 'pause' : 'play');
            } else if (move) {
                this.move(view, move);
            }
        });
        stage.addEventListener('keydown', (event) => {
            const move = { ArrowLeft: 'left', ArrowRight: 'right', ArrowUp: 'up', ArrowDown: 'down', '+': 'in', '=': 'in', '-': 'out' }[event.key];
            if (move) {
                event.preventDefault();
                this.move(view, move);
            }
        });
        document.getElementById('enlarge-modal')?.addEventListener('hidden.bs.modal', () => this.closeFull(), { once: true });
    }

    closeFull() {
        this.full?.view.release();
        this.full = null;
    }

    // Turns the camera around the scene's centre, or brings it nearer
    move(view, move) {
        const { camera, orbit } = view;
        const offset = camera.position.clone().sub(orbit.target);
        const spherical = new THREE.Spherical().setFromVector3(offset);
        if ('left' === move || 'right' === move) {
            spherical.theta += 'left' === move ? -STEP : STEP;
        } else if ('up' === move || 'down' === move) {
            spherical.phi = THREE.MathUtils.clamp(spherical.phi + ('up' === move ? -STEP : STEP), 0.05, Math.PI - 0.05);
        } else {
            spherical.radius = THREE.MathUtils.clamp(spherical.radius * ('in' === move ? 0.8 : 1.25), orbit.minDistance, orbit.maxDistance);
        }
        camera.position.copy(orbit.target).add(new THREE.Vector3().setFromSpherical(spherical));
        camera.lookAt(orbit.target);
    }

    // The button's icon and text: "Play" or "Pause"
    label(button, icon) {
        const content = this.iconsTarget.content.querySelector(`[data-icon="${icon}"]`);
        if (button && content) {
            button.replaceChildren(...[...content.childNodes].map((node) => node.cloneNode(true)));
        }
    }

    /*
     * A live drawing in that stage: a canvas and the labels' layer, fitted to the stage. Null without WebGL: the
     * failure note is shown instead. keep: the canvas is read back once drawn (the still picture).
     */
    view(stage, { keep = false, orbit = false } = {}) {
        const { width, height } = stage.getBoundingClientRect();
        if (width < 1 || height < 1) {
            // Not laid out yet (a closed modal, a hidden page): its observer draws it later
            if (orbit) {
                return this.liveView(stage, 1, 1, keep, orbit);
            }

            return null;
        }

        return this.liveView(stage, width, height, keep, orbit);
    }

    liveView(stage, width, height, keep, withOrbit) {
        let renderer;
        try {
            renderer = new THREE.WebGLRenderer({ antialias: true, preserveDrawingBuffer: keep, powerPreference: 'low-power' });
        } catch {
            this.failureTarget.hidden = false;
            this.placeholderTarget?.remove();

            return null;
        }
        const built = withOrbit ? buildScene(this.sceneValue, this.colors) : this.built;
        built.scene.background = this.colors.background;
        renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        const labels = new CSS2DRenderer();
        labels.domElement.className = 'markdown-scene-labels';
        const camera = new THREE.PerspectiveCamera(40, 1, 0.1, 1000);

        stage.querySelectorAll('canvas, .markdown-scene-still, .markdown-scene-labels').forEach((node) => node.remove());
        stage.append(renderer.domElement, labels.domElement);
        if (this.hasPlaceholderTarget && stage === this.stageTarget) {
            this.placeholderTarget.remove();
        }

        let orbit = null;
        if (withOrbit) {
            orbit = new OrbitControls(camera, renderer.domElement);
            orbit.enablePan = false;
            orbit.enableDamping = true;
        }
        const fit = (w, h) => {
            renderer.setSize(w, h, false);
            labels.setSize(w, h);
            camera.aspect = w / h;
            built.frame(camera);
            if (orbit) {
                orbit.target.copy(built.centre);
                orbit.minDistance = built.radius * 0.3;
                orbit.maxDistance = camera.position.distanceTo(built.centre) * 4;
                orbit.update();
            }
        };
        fit(width, height);

        // Full screen: the stage's size follows the modal (shown after this click, then resized)
        const observer = withOrbit ? new ResizeObserver(([entry]) => {
            const { width: w, height: h } = entry.contentRect;
            if (w >= 1 && h >= 1) {
                fit(w, h);
            }
        }) : null;
        observer?.observe(stage);

        return {
            renderer,
            camera,
            orbit,
            canvas: renderer.domElement,
            draw(t) {
                built.place(t);
                renderer.render(built.scene, camera);
                labels.render(built.scene, camera);
            },
            release() {
                observer?.disconnect();
                orbit?.dispose();
                renderer.setAnimationLoop(null);
                renderer.dispose();
                renderer.forceContextLoss();
                renderer.domElement.remove();
                if (withOrbit) {
                    built.dispose();
                    labels.domElement.remove();
                }
            },
        };
    }
}
