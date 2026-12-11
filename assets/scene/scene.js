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
    const glowing = data.objects.some((object) => object.glow);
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
    for (const t of data.animated ? Array.from({ length: 25 }, (_, k) => k * 0.5) : [0]) {
        place(t);
        scene.updateMatrixWorld(true);
        scene.traverse((node) => {
            if (node.isMesh || node.isLine) {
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

// One object: group (position) > axis (tilt, rotation) > body (spin)
function item(object, colors, glowing, lit) {
    const group = new THREE.Group();
    const axis = new THREE.Group();
    const body = new THREE.Group();
    group.add(axis);
    axis.add(body);
    const entry = { group, axis, body, updates: [], phase: 0, circle: null };
    const size = object.size ?? [];
    let top = 1;

    const shape = mesh(object, colors);
    if (shape) {
        body.add(shape.mesh);
        top = shape.top;
        if (shape.edges) {
            body.add(new THREE.LineSegments(new THREE.EdgesGeometry(shape.mesh.geometry), new THREE.LineBasicMaterial({ color: colors.body })));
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
            const length = Math.max(...(size.length ? size : [1])) * 1.6;
            axis.add(line([new THREE.Vector3(0, -length, 0), new THREE.Vector3(0, length, 0)], colors.body));
        }
    }
    if (lit) {
        group.add(new THREE.PointLight(0xfff4e0, 3, 0, 0));
    }
    if (object.name && 'line' !== object.shape && 'arrow' !== object.shape) {
        const tag = label(object.name);
        if ('tube' === object.shape) {
            tag.position.set(...object.through.at(-1));
            tag.position.y += (size[0] ?? 0.2) + 0.3;
        } else {
            tag.position.set(0, top + 0.3, 0);
        }
        group.add(tag);
    }
    if (undefined !== object.orbit) {
        const circle = new THREE.LineLoop(
            new THREE.BufferGeometry().setFromPoints(Array.from({ length: 128 }, (_, k) => onPlane(object.plane ?? 'xz', (k / 128) * Math.PI * 2, object.radius))),
            new THREE.LineBasicMaterial({ color: colors.muted, transparent: true, opacity: glowing ? 0.6 : 0.8 }),
        );
        entry.circle = circle;
    }

    return entry;
}

function mesh(object, colors) {
    const size = object.size ?? [];
    const material = surface(object, colors);
    switch (object.shape) {
        case 'sphere': {
            const radii = 3 === size.length ? size : [size[0] ?? 1, size[0] ?? 1, size[0] ?? 1];
            const shape = new THREE.Mesh(new THREE.SphereGeometry(1, 48, 24), material);
            shape.scale.set(...radii);

            return { mesh: shape, top: radii[1], edges: false };
        }
        case 'box': {
            const [w, h, d] = 3 === size.length ? size : [size[0] ?? 1, size[0] ?? 1, size[0] ?? 1];

            return { mesh: new THREE.Mesh(new THREE.BoxGeometry(w, h, d), material), top: h / 2, edges: true };
        }
        case 'cylinder':
        case 'cone': {
            const radius = size[0] ?? 1;
            const height = size[1] ?? radius * 2;
            const sides = object.sides ?? 48;
            const geometry = 'cone' === object.shape
                ? new THREE.ConeGeometry(radius, height, sides)
                : new THREE.CylinderGeometry(radius, radius, height, sides);
            if (4 === sides) {
                // A square base faces the viewer, not a corner
                geometry.rotateY(Math.PI / 4);
            }

            return { mesh: new THREE.Mesh(geometry, material), top: height / 2, edges: sides <= 12 };
        }
        case 'tube': {
            const points = object.through.map((point) => new THREE.Vector3(...point));
            const geometry = new THREE.TubeGeometry(new THREE.CatmullRomCurve3(points), 16 * points.length, size[0] ?? 0.2, 16);

            return { mesh: new THREE.Mesh(geometry, material), top: 0, edges: false };
        }
        case 'point':
            return { mesh: new THREE.Mesh(new THREE.SphereGeometry(size[0] ?? 0.08, 16, 8), material), top: size[0] ?? 0.08, edges: false };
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
    }
    let draw;
    if ('arrow' === object.shape) {
        const arrow = new THREE.ArrowHelper(new THREE.Vector3(1, 0, 0), new THREE.Vector3(), 1, color);
        entry.body.add(arrow);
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
    const { color, opacity } = tint(object, colors);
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

    return { color, opacity: object.opacity ?? 1 };
}

function vector(formulas) {
    const parts = formulas.map(formula);
    const moves = formulas.some((text) => /\bt\b/i.test(text));

    // 1/0, sqrt(-1): a value that is no number is 0, otherwise one object leaves the whole scene without a size to frame
    const finite = (value) => (Number.isFinite(value) ? value : 0);

    return { at: (t) => new THREE.Vector3(...parts.map((part) => finite(part(t)))), moves };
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
