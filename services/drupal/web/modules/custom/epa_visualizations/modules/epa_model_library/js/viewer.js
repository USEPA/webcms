(function (Drupal, once, settings) {
  'use strict';

  const viewers = new WeakMap();
  Drupal.behaviors.epaMesh = {
    attach(context) {
      for (const root of once('epa-mesh', '.epa-mesh', context)) {
        const lifetime = new AbortController();
        viewers.set(root, lifetime);
        const panel = document.createElement('div');
        root.insertBefore(panel, root.querySelector('a'));
        lifetime.signal.addEventListener('abort', () => panel.remove());
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        panel.append(status);
        const button = (label, action) => {
          const control = document.createElement('button');
          control.type = 'button';
          control.className = 'usa-button usa-button--outline';
          control.textContent = label;
          control.addEventListener('click', action);
          panel.append(control);
          return control;
        };
        const start = button(Drupal.t('View in 3D'), async () => {
          start.disabled = true;
          status.textContent = Drupal.t('Loading model…');
          try {
            const path = settings.epaMeshPath;
            const [T, loader, response] = await Promise.all([
              import(path + 'three.js'),
              import(path + (root.dataset.format === 'obj' ? 'OBJLoader.js' : 'STLLoader.js')),
              fetch(root.querySelector('a').href, { signal: lifetime.signal }),
            ]);
            if (!response.ok) throw new Error();
            const data = await response.arrayBuffer();
            lifetime.signal.throwIfAborted();
            const renderer = new T.WebGLRenderer({ antialias: true });
            const scene = new T.Scene();
            const camera = new T.PerspectiveCamera(45, 1, 0.01, 100);
            const surface = new T.MeshNormalMaterial({ side: T.DoubleSide });
            const observer = new ResizeObserver(draw);
            lifetime.signal.addEventListener('abort', () => {
              observer.disconnect();
              scene.traverse((node) => node.geometry?.dispose());
              surface.dispose();
              renderer.dispose();
            });
            const model = root.dataset.format === 'obj'
              ? new loader.OBJLoader().parse(new TextDecoder().decode(data))
              : new T.Mesh(new loader.STLLoader().parse(data), surface);
            model.traverse((node) => {
              if (node.isMesh && node.material !== surface) {
                node.material.dispose();
                node.material = surface;
              }
            });
            const sphere = new T.Box3().setFromObject(model).getBoundingSphere(new T.Sphere());
            model.position.copy(sphere.center).negate();
            const pivot = new T.Group();
            pivot.add(model);
            pivot.scale.setScalar(1 / sphere.radius);
            scene.add(pivot);
            scene.background = new T.Color(0xf1f3f6);
            const canvas = renderer.domElement;
            canvas.setAttribute('aria-hidden', 'true');
            canvas.style.width = '100%';
            canvas.style.display = 'block';
            panel.insertBefore(canvas, start);
            let zoom = 1;
            function draw() {
              const width = Math.max(1, panel.clientWidth);
              const height = Math.min(width, 480);
              renderer.setSize(width, height, false);
              camera.aspect = width / height;
              camera.position.z = 3 / zoom;
              camera.updateProjectionMatrix();
              renderer.render(scene, camera);
            }
            observer.observe(panel);
            draw();
            start.hidden = true;
            const rotate = (axis, angle) => () => {
              pivot.rotation[axis] += angle;
              draw();
            };
            const left = button(Drupal.t('Rotate left'), rotate('y', -0.25));
            button(Drupal.t('Rotate right'), rotate('y', 0.25));
            button(Drupal.t('Tilt up'), rotate('x', -0.25));
            button(Drupal.t('Tilt down'), rotate('x', 0.25));
            button(Drupal.t('Zoom in'), () => { zoom = Math.min(2, zoom * 1.2); draw(); });
            button(Drupal.t('Zoom out'), () => { zoom = Math.max(0.5, zoom / 1.2); draw(); });
            button(Drupal.t('Reset view'), () => { pivot.rotation.set(0, 0, 0); zoom = 1; draw(); });
            status.textContent = Drupal.t('Model ready. Use the buttons to change the view.');
            left.focus();
          }
          catch {
            status.textContent = Drupal.t('The 3D preview is unavailable. You can still read the description or download the file.');
            start.disabled = false;
          }
        });
      }
    },
    detach(context, settings, trigger) {
      if (trigger === 'unload') {
        for (const root of once.remove('epa-mesh', '.epa-mesh', context)) {
          viewers.get(root)?.abort();
          viewers.delete(root);
        }
      }
    },
  };
})(Drupal, once, drupalSettings);
