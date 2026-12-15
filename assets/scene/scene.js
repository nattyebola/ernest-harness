/*
 * Builds a ```scene block with three.js (docs/rendering.md, "3D scenes"): the scene the server
 * read (App\Scene\SceneRequest, as JSON), never the model's text. Shapes, labels, orbits and formulas of the time;
 * the frame of the scene (background, labels, lines, a shape without colour) in the colours of the Bootstrap theme,
 * read from the page like the diagrams' (diagram_controller.js): a scene follows the 26 themes, light or dark.
 *
 * The camera is placed here, never by the model: everything the scene shows over a few seconds of motion fits the
 * stage, whatever its shape (at 375 px a camera chosen by the model cut planets off).
 */
import * as THREE from 'three';
import { CSS2DObject } from 'three/addons/renderers/CSS2DRenderer.js';
import { formula } from './formula.js';

// The colours of the theme a scene may name (`color primary`)
const THEME_COLORS = ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'light', 'dark'];
// Lights of `glow` objects at most: each one adds uniforms to every shader, and 80 of them can exceed what a phone's GPU
// compiles (a black scene). Further glowing objects still shine, without lighting the others.
const MAX_LIGHTS = 8;
// The instants the framing looks at: the first 12 seconds of motion
const INSTANTS = Array.from({ length: 49 }, (_, k) => k * 0.25);
// How long an object takes to appear and to vanish (`during`), in seconds, a quarter of a short window at most
const FADE = 0.15;

/** The theme's colours as computed in the element (its colour mode), for three.js. */
export function themeColors(element) {
    const background = new THREE.Color().setStyle(opaque(computed(element, 'var(--bs-tertiary-bg)')).color);
    // A translucent colour (Bootstrap's --bs-secondary-color is) as it looks over the scene's background
    const color = (value) => {
        const { color: rgb, alpha } = opaque(computed(element, value));

        return new THREE.Color().setStyle(rgb).lerp(background, 1 - alpha);
    };

    return {
        background,
        body: color('var(--bs-body-color)'),
        muted: color('var(--bs-secondary-color)'),
        shape: color('var(--bs-primary)'),
        named: Object.fromEntries(THEME_COLORS.map((name) => [name, color(`var(--bs-${name})`)])),
    };
}

// A CSS colour as the browser computes it (`rgb(…)`), from a probe in the element
function computed(element, value) {
    const probe = document.createElement('span');
    probe.hidden = true;
    probe.style.color = value;
    element.append(probe);
    const color = getComputedStyle(probe).color;
    probe.remove();

    return color;
}

// `rgba(r, g, b, a)` as `rgb(r, g, b)` and its alpha (three.js colours have none)
function opaque(css) {
    const match = css.match(/^rgba\(([^,]+),([^,]+),([^,]+),([^)]+)\)$/);

    return match ? { color: `rgb(${match[1]},${match[2]},${match[3]})`, alpha: Number(match[4]) } : { color: css, alpha: 1 };
}

/**
 * The scene: three.js objects, placed at a time by place(t), and the camera that shows them all on a stage of that
 * width-to-height ratio (frame()).
 */
export function buildScene(data, colors) {
    const scene = new THREE.Scene();
    // Lit by its glowing objects alone only when one always shines: between two flashes the scene would be dark
    const glowing = data.objects.some((object) => object.glow && shines(object));
    scene.add(new THREE.AmbientLight(0xffffff, glowing ? 0.35 : 0.9));
    if (!glowing) {
        const light = new THREE.DirectionalLight(0xffffff, 1.8);
        light.position.set(5, 10, 7);
        scene.add(light);
    }

    let lights = 0;
    const items = data.objects.map((object) => item(object, colors, glowing, object.glow && lights++ < MAX_LIGHTS));
    items.forEach((entry, index) => {
        // A carried object (`on`) hangs on its carrier's spinning body: it follows its position, rotations and spin,
        // its own values read in that frame (the server refused carriers in a loop)
        const carrier = data.objects[index].on;
        (undefined === carrier ? scene : items[carrier].body).add(entry.group);
        if (entry.circle) {
            scene.add(entry.circle);
        }
    });
    spreadSharedOrbits(data.objects, items);
    data.objects.forEach((object, index) => {
        if (fades(data.objects, index)) {
            prepareFade(items[index]);
        }
    });

    const place = (t) => {
        const placed = new Set();
        const placeOne = (index) => {
            if (placed.has(index)) {
                return;
            }
            placed.add(index);
            const entry = items[index];
            const object = data.objects[index];
            if (undefined !== object.on) {
                placeOne(object.on);
            }
            for (const update of entry.updates) {
                update(t);
            }
            // What a vanished object carries vanishes with it
            entry.presence = presence(object, t) * (items[object.on]?.presence ?? 1);
            if (entry.faded) {
                fade(entry, entry.presence * entry.opacity(t) * (entry.shrunk ? 0 : 1));
            }
            if ('tube' !== object.shape) {
                // It swells as it appears; a tube would grow from the origin of its points, not from where it is
                entry.solid.scale.copy(entry.dimensions).multiplyScalar(0.6 + 0.4 * presence(object, t));
            }
            if (undefined !== object.orbit) {
                // The object it turns around is placed first (the server refused loops), maybe carried by another:
                // its place in the scene, not in its carrier's frame
                placeOne(object.orbit);
                const around = items[object.orbit].group;
                around.updateWorldMatrix(true, false);
                const centre = around.getWorldPosition(new THREE.Vector3());
                const angle = entry.phase + (object.period ? (t / object.period) * Math.PI * 2 : 0);
                entry.group.position.copy(centre).add(onPlane(object.plane ?? 'xz', angle, object.radius));
                entry.circle.position.copy(centre);
            }
            if (object.spin) {
                entry.body.rotation.y = (t / object.spin) * Math.PI * 2;
            }
        };
        items.forEach((_, index) => placeOne(index));
    };

    // What the scene shows over a few seconds of motion: the corners of each shape's own box, at each instant (tighter
    // than the corners of one box around everything, which a view from the side makes much wider)
    const corners = [];
    // A brief object is framed where it appears: the regular instants could all miss it
    const windows = data.objects.flatMap(({ during }) => during ? [0.25, 0.5, 0.75].map((part) => during[0] + (during[1] - during[0]) * part) : []);
    for (const t of data.animated ? new Set([...INSTANTS, ...windows]) : [0]) {
        place(t);
        scene.updateMatrixWorld(true);
        scene.traverse((node) => {
            if ((node.isMesh || node.isLine) && node.visible) {
                node.geometry.computeBoundingBox();
                const { min, max } = node.geometry.boundingBox;
                for (let k = 0; k < 8; k++) {
                    corners.push(new THREE.Vector3(k & 1 ? max.x : min.x, k & 2 ? max.y : min.y, k & 4 ? max.z : min.z).applyMatrix4(node.matrixWorld));
                }
            }
        });
    }
    place(0);
    const box = new THREE.Box3().setFromPoints(corners.filter((corner) => Number.isFinite(corner.x + corner.y + corner.z)));
    const centre = box.isEmpty() ? new THREE.Vector3() : box.getCenter(new THREE.Vector3());
    const radius = box.isEmpty() ? 1 : Math.max(box.getSize(new THREE.Vector3()).length() / 2, 0.5);

    return {
        scene,
        centre,
        radius,
        animated: Boolean(data.animated),
        place,
        // A camera seeing the whole scene from above and in front, on a stage of that ratio: the nearest distance at
        // which every corner of what the scene shows stays inside the view, a margin around it
        frame(camera) {
            const direction = new THREE.Vector3(0.6, 0.7, 1.2).normalize();
            const right = new THREE.Vector3(0, 1, 0).cross(direction).normalize();
            const up = direction.clone().cross(right);
            const tanY = Math.tan(THREE.MathUtils.degToRad(camera.fov) / 2) * 0.88;
            const tanX = tanY * camera.aspect;
            let distance = radius;
            for (const corner of corners) {
                const offset = corner.clone().sub(centre);
                const depth = offset.dot(direction);
                distance = Math.max(distance, Math.abs(offset.dot(right)) / tanX + depth, Math.abs(offset.dot(up)) / tanY + depth);
            }
            camera.near = distance / 100;
            camera.far = distance * 10;
            camera.position.copy(centre).addScaledVector(direction, distance);
            camera.lookAt(centre);
            camera.updateProjectionMatrix();
        },
        dispose() {
            scene.traverse((node) => {
                node.geometry?.dispose();
                node.material?.dispose();
            });
        },
    };
}

// How much of an object is there at that time, 0 to 1: its window (`during`), appearing and vanishing smoothly. Whole at
// once when it is there from the start: the still picture is the scene at t = 0.
function presence({ during }, t) {
    if (!during) {
        return 1;
    }
    const [start, end, repetition] = during;
    const since = t - start;
    const elapsed = repetition && since > 0 ? since % repetition : since;
    const length = end - start;
    if (elapsed < 0 || elapsed >= length) {
        return 0;
    }
    const edge = Math.min(FADE, length / 4);
    const appeared = 0 === start && t < edge ? 1 : elapsed / edge;

    return THREE.MathUtils.smoothstep(Math.min(appeared, (length - elapsed) / edge), 0, 1);
}

// Whether a glowing object is there all along
function shines(object) {
    const opacity = number(object.opacity ?? '1');
    const size = (object.size ?? ['1']).map(number);

    return INSTANTS.every((t) => presence(object, t) > 0 && opacity.at(t) > 0 && size.some((part) => part.at(t) > 0));
}

// Whether something makes it vanish: its window, its opacity, its size, or its carrier's window
function fades(objects, index) {
    const { during, opacity, size, on } = objects[index];

    return Boolean(during) || [opacity ?? '1', ...(size ?? [])].some((text) => number(text).moves) || carriedByBrief(objects, on);
}

function carriedByBrief(objects, index) {
    return undefined !== index && (Boolean(objects[index].during) || carriedByBrief(objects, objects[index].on));
}

// Keeps what fades in an object, with the opacity it has when whole. Called before anything is faded, its carried
// objects left out (they fade by themselves).
function prepareFade(entry) {
    entry.faded = entry.parts.filter(Boolean).flatMap((part) => {
        const nodes = [];
        part.traverse((node) => (node.isMesh || node.isLine) && nodes.push(node));

        return nodes;
    }).map((node) => {
        const whole = node.material.opacity;
        if (1 === whole) {
            // Drawn before the translucent shapes, like the opaque ones: a flash inside a glass cylinder is seen
            node.renderOrder = -1;
        }
        // Set once for all: three.js compiles it into the shader
        node.material.transparent = true;

        return { node, whole };
    });
}

function fade(entry, amount) {
    for (const { node, whole } of entry.faded) {
        node.visible = amount > 0.001;
        node.material.opacity = whole * amount;
    }
    if (entry.tag) {
        entry.tag.visible = amount > 0.001;
        entry.tag.element.style.opacity = amount;
    }
    if (entry.light) {
        // Never `visible`: the number of lights is compiled into every shader
        entry.light.intensity = entry.light.userData.whole * amount;
    }
}

// One object: group (position) > axis (tilt, rotation) > body (spin) > solid (size)
function item(object, colors, glowing, lit) {
    const group = new THREE.Group();
    const axis = new THREE.Group();
    const body = new THREE.Group();
    group.add(axis);
    axis.add(body);
    const solid = new THREE.Group();
    body.add(solid);
    const opacity = number(object.opacity ?? '1');
    // parts: what is drawn of it, for prepareFade(); opacity: the one that moves (a still one is in the surface)
    const entry = {
        group, axis, body, solid, updates: [], phase: 0, circle: null, tag: null, light: null, parts: [],
        dimensions: new THREE.Vector3(1, 1, 1), shrunk: false, presence: 1,
        opacity: opacity.moves ? (t) => THREE.MathUtils.clamp(opacity.at(t), 0, 1) : () => 1,
    };

    const shape = mesh(object, colors);
    if (shape) {
        solid.add(shape.mesh);
        if (shape.edges) {
            solid.add(new THREE.LineSegments(new THREE.EdgesGeometry(shape.mesh.geometry), new THREE.LineBasicMaterial({ color: colors.body })));
        }
        if (shape.dimensions) {
            entry.updates.push((t) => {
                entry.dimensions.copy(shape.dimensions(t));
                entry.shrunk = Math.max(...entry.dimensions.toArray()) < 0.001;
            });
            entry.updates[0](0);
        }
    }

    if ('line' === object.shape || 'arrow' === object.shape) {
        segment(object, colors, entry);
    }
    if (object.ring) {
        const [inner, outer] = object.ring;
        const ring = new THREE.Mesh(
            new THREE.RingGeometry(inner, outer, 96),
            new THREE.MeshStandardMaterial({ color: tint(object, colors).color, side: THREE.DoubleSide, transparent: true, opacity: 0.7 }),
        );
        ring.rotation.x = -Math.PI / 2;
        axis.add(ring);
        entry.parts.push(ring);
    }
    if (object.at) {
        const at = vector(object.at);
        group.position.copy(at.at(0));
        if (at.moves) {
            entry.updates.push((t) => group.position.copy(at.at(t)));
        }
    }
    if (object.rotate) {
        const rotate = vector(object.rotate);
        const turn = (t) => {
            const degrees = rotate.at(t);
            axis.rotation.set(...degrees.toArray().map(THREE.MathUtils.degToRad));
        };
        turn(0);
        if (rotate.moves) {
            entry.updates.push(turn);
        }
    }
    if (undefined !== object.tilt) {
        axis.rotation.z = THREE.MathUtils.degToRad(object.tilt);
        if ('sphere' === object.shape) {
            // A tilted sphere's axis is drawn: the tilt is what the scene shows (the seasons, for instance)
            const pole = line([new THREE.Vector3(0, -1.6, 0), new THREE.Vector3(0, 1.6, 0)], colors.body);
            axis.add(pole);
            entry.parts.push(pole);
            const stretch = () => pole.scale.setScalar(Math.max(...entry.dimensions.toArray()));
            stretch();
            entry.updates.push(stretch);
        }
    }
    if (lit) {
        entry.light = new THREE.PointLight(0xfff4e0, 3, 0, 0);
        entry.light.userData.whole = entry.light.intensity;
        group.add(entry.light);
    }
    if (object.name && 'line' !== object.shape && 'arrow' !== object.shape) {
        const tag = label(object.name);
        if ('tube' === object.shape) {
            tag.position.set(...object.through.at(-1));
            tag.position.y += number(object.size?.[0] ?? '0.2').at(0) + 0.3;
        } else {
            const raise = () => tag.position.set(0, entry.dimensions.y * shape.top + 0.3, 0);
            raise();
            entry.updates.push(raise);
        }
        group.add(tag);
        entry.tag = tag;
    }
    if (undefined !== object.orbit) {
        const circle = new THREE.LineLoop(
            new THREE.BufferGeometry().setFromPoints(Array.from({ length: 128 }, (_, k) => onPlane(object.plane ?? 'xz', (k / 128) * Math.PI * 2, object.radius))),
            new THREE.LineBasicMaterial({ color: colors.muted, transparent: true, opacity: glowing ? 0.6 : 0.8 }),
        );
        entry.circle = circle;
    }
    entry.parts.push(solid, entry.segment, entry.circle);

    return entry;
}

// The shape at size 1, with its dimensions at a time (its scale), and where its top is for a height of 1. A tube is built
// at its size: its thickness is no scale.
function mesh(object, colors) {
    const size = (object.size ?? []).map(number);
    const material = surface(object, colors);
    // A size that goes below 0 is nothing, not a shape turned inside out
    const at = (index, t, fallback) => (size[index] ? Math.max(0, size[index].at(t)) : fallback);
    const threeSizes = (t) => new THREE.Vector3(at(0, t, 1), at(1, t, at(0, t, 1)), at(2, t, at(0, t, 1)));
    switch (object.shape) {
        case 'sphere':
            return { mesh: new THREE.Mesh(new THREE.SphereGeometry(1, 48, 24), material), dimensions: threeSizes, top: 1, edges: false };
        case 'box':
            return { mesh: new THREE.Mesh(new THREE.BoxGeometry(1, 1, 1), material), dimensions: threeSizes, top: 0.5, edges: true };
        case 'cylinder':
        case 'cone': {
            const sides = object.sides ?? 48;
            const geometry = 'cone' === object.shape
                ? new THREE.ConeGeometry(1, 1, sides)
                : new THREE.CylinderGeometry(1, 1, 1, sides);
            if (4 === sides) {
                // A square base faces the viewer, not a corner
                geometry.rotateY(Math.PI / 4);
            }
            const dimensions = (t) => {
                const radius = at(0, t, 1);

                return new THREE.Vector3(radius, at(1, t, radius * 2), radius);
            };

            return { mesh: new THREE.Mesh(geometry, material), dimensions, top: 0.5, edges: sides <= 12 };
        }
        case 'tube': {
            const points = object.through.map((point) => new THREE.Vector3(...point));
            const geometry = new THREE.TubeGeometry(new THREE.CatmullRomCurve3(points), 16 * points.length, at(0, 0, 0.2), 16);

            return { mesh: new THREE.Mesh(geometry, material), dimensions: null, top: 0, edges: false };
        }
        case 'point': {
            const dimensions = (t) => new THREE.Vector3().setScalar(at(0, t, 0.08));

            return { mesh: new THREE.Mesh(new THREE.SphereGeometry(1, 16, 8), material), dimensions, top: 1, edges: false };
        }
        default:
            return null;
    }
}

// A line or an arrow, its ends formulas of the time
function segment(object, colors, entry) {
    const from = vector(object.from);
    const to = vector(object.to);
    const color = tint(object, colors, colors.body).color;
    const tag = object.name ? label(object.name) : null;
    if (tag) {
        entry.group.add(tag);
        entry.tag = tag;
    }
    let draw;
    if ('arrow' === object.shape) {
        const arrow = new THREE.ArrowHelper(new THREE.Vector3(1, 0, 0), new THREE.Vector3(), 1, color);
        entry.body.add(arrow);
        entry.segment = arrow;
        draw = (a, b) => {
            const direction = b.clone().sub(a);
            const length = Math.max(direction.length(), 1e-6);
            arrow.position.copy(a);
            arrow.setDirection(direction.normalize());
            arrow.setLength(length, Math.min(0.4, length * 0.2), Math.min(0.25, length * 0.12));
        };
    } else {
        const shape = line([new THREE.Vector3(), new THREE.Vector3(1, 0, 0)], color);
        entry.body.add(shape);
        entry.segment = shape;
        draw = (a, b) => {
            shape.geometry.setFromPoints([a, b]);
            shape.geometry.computeBoundingSphere();
        };
    }
    const update = (t) => {
        const [a, b] = [from.at(t), to.at(t)];
        draw(a, b);
        tag?.position.copy(b.clone().lerp(a, 0.1));
    };
    update(0);
    if (from.moves || to.moves) {
        entry.updates.push(update);
    }
}

function surface(object, colors) {
    const { color } = tint(object, colors);
    // An opacity that moves is applied at each frame (fade())
    const still = number(object.opacity ?? '1');
    const opacity = still.moves ? 1 : THREE.MathUtils.clamp(still.at(0), 0, 1);
    const options = { color, transparent: opacity < 1, opacity };
    if (object.glow) {
        return new THREE.MeshBasicMaterial(options);
    }

    return new THREE.MeshStandardMaterial({ ...options, roughness: 0.7, metalness: 0.05, side: opacity < 1 ? THREE.DoubleSide : THREE.FrontSide });
}

// The object's colour: a colour of the theme by its name, any CSS colour, else the theme's
function tint(object, colors, fallback = colors.shape) {
    let color = fallback.clone();
    if (object.color) {
        // Own keys only: `color constructor` reached Object's prototype and broke the whole scene
        if (Object.hasOwn(colors.named, object.color)) {
            color = colors.named[object.color].clone();
        } else {
            const parsed = new THREE.Color();
            // three.js keeps the colour and warns on an unknown name: the theme's colour stays
            const known = object.color.startsWith('#') || Object.hasOwn(THREE.Color.NAMES, object.color);
            color = known ? parsed.setStyle(object.color) : color;
        }
    }

    return { color };
}

function vector(formulas) {
    const parts = formulas.map(number);

    return { at: (t) => new THREE.Vector3(...parts.map((part) => part.at(t))), moves: parts.some((part) => part.moves) };
}

// One formula: its value at a time, and whether it depends on the time
function number(text) {
    const value = formula(text);

    return {
        // 1/0, sqrt(-1): a value that is no number is 0, otherwise one object leaves the whole scene without a size to frame
        at(t) {
            const result = value(t);

            return Number.isFinite(result) ? result : 0;
        },
        moves: /\bt\b/i.test(text),
    };
}

function line(points, color) {
    return new THREE.Line(new THREE.BufferGeometry().setFromPoints(points), new THREE.LineBasicMaterial({ color }));
}

function label(text) {
    const element = document.createElement('span');
    element.className = 'markdown-scene-label';
    element.textContent = text;

    return new CSS2DObject(element);
}

function onPlane(plane, angle, radius) {
    const [a, b] = [Math.cos(angle) * radius, Math.sin(angle) * radius];
    if ('xy' === plane) {
        return new THREE.Vector3(a, b, 0);
    }
    if ('yz' === plane) {
        return new THREE.Vector3(0, b, a);
    }

    // Seen from above, counter-clockwise like the planets
    return new THREE.Vector3(a, 0, -b);
}

// Objects sharing one orbit (same centre, radius and plane) are spread evenly; an orbit starts on x at t = 0, so
// formulas of t and orbits stay in step (a crank pin on an orbit, its rod a formula)
function spreadSharedOrbits(objects, items) {
    const shared = new Map();
    objects.forEach((object, index) => {
        if (undefined !== object.orbit) {
            const key = `${object.orbit}:${object.radius}:${object.plane ?? 'xz'}`;
            shared.set(key, [...(shared.get(key) ?? []), index]);
        }
    });
    for (const indexes of shared.values()) {
        indexes.forEach((index, k) => {
            items[index].phase = (k / indexes.length) * Math.PI * 2;
        });
    }
}
