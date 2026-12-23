(function (Drupal, once, drupalSettings) {
  'use strict';

  const instances = new WeakMap();
  let serial = 0;
  Drupal.behaviors.epaRespiratory = {
    attach(context) {
      for (const root of once('epa-respiratory', '.epa-respiratory', context)) {
        const lifetime = new AbortController();
        instances.set(root, lifetime);
        mount(root, lifetime);
      }
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') return;
      for (const root of once.remove(
        'epa-respiratory',
        '.epa-respiratory',
        context,
      )) {
        instances.get(root)?.abort();
        instances.delete(root);
      }
    },
  };
  function mount(root, lifetime) {
    // Cached blocks may appear repeatedly, including in a Layout Builder preview.
    const prefix = 'respiratory-' + ++serial + '-';
    const part = (name) => root.querySelector('[data-part="' + name + '"]');
    for (const [key, attr] of Object.entries({
      part: 'id',
      unit: 'name',
      for: 'for',
      'aria-controls': 'aria-controls',
      'aria-labelledby': 'aria-labelledby',
      'aria-describedby': 'aria-describedby',
    })) {
      root
        .querySelectorAll('[data-' + key + ']')
        .forEach((el) =>
          el.setAttribute(attr, prefix + el.getAttribute('data-' + key)),
        );
    }
    const observer = new ResizeObserver(() => {
      resizeViewer();
      resizeFfdViewer();
    });
    let THREE;
    let STLLoader;
    let STLExporter;
    let OBJLoader;
    let OrbitControls;
    let TransformControls;

    const API_BASE = new URL(drupalSettings.epaVisualizations.generation, window.location.origin);
    const basepath = drupalSettings.epaVisualizations.assets;
    const localModulePath = basepath + 'js/';
    const POLL_INTERVAL_MS = 2000;

    let alertBox;
    let progressPanel;
    let statusText;
    let progress;
    let progressText;
    let viewerElement;
    let autorotateButton;
    let orbitButton;
    let transparencySlider;
    let baseModelSelect;
    let heightUnitRadios;
    let weightUnitRadios;
    let useFfdButton;
    let useDefaultUpperButton;
    let resetModelButton;
    let lowerResults;
    let lowerOptions;
    let tabs;
    let tabPanels;

    let renderer;
    let scene;
    let camera;
    let controls;
    let modelMesh;
    let defaultModelGroup;
    let defaultFaceMesh;
    let defaultUpperAirwayGroup;
    let mainFfdAirwayGroup;
    let defaultFaceBasePositions;
    let defaultFaceMorphPositions;
    let defaultFaceMorphValues = [];
    let animationFrame;
    let isAutorotating = false;
    let isOrbitEnabled = true;
    let defaultModelLoadId = 0;
    let ffdRenderer;
    let ffdScene;
    let ffdCamera;
    let ffdControls;
    let ffdTransformControls;
    const resolution = part('lung-resolution');
    const drafts = new Map();
    let ffdModels = [];
    let ffdFaceModel;
    let ffdLatticeMesh;
    let ffdControlPoints = [];
    let ffdLatticeGeometry;
    let ffdDeformationData = [];
    let ffdSelectedControlPoints = [];
    let ffdSelectionGroup;
    let ffdLatticeBuildId = 0;
    let ffdAnimationFrame;
    let ffdViewerInitialized = false;
    let ffdSelectedModel = 1;

    function setStatus(message, type = 'info') {
      alertBox.hidden = type !== 'error';
      statusText.textContent = alertBox.hidden ? message : '';
      if (!alertBox.hidden)
        alertBox.querySelector('.usa-alert__text').textContent = message;
    }
    function setProgressVisible(visible) {
      if (progressPanel) progressPanel.hidden = !visible;
    }

    function updateProgress(message) {
      progressText.textContent = message;

      if (message === 'Done') {
        progress.value = 100;
        return;
      }

      const match = message.match(/(\d+)\s+of\s+(\d+)\s+complete/i);
      if (match) {
        const completed = Number(match[1]);
        const total = Number(match[2]);
        progress.value = total > 0 ? Math.round((completed / total) * 100) : 0;
        return;
      }

      if (/^running/i.test(message)) {
        progress.value = Math.max(progress.value, 5);
      } else if (/adjusting model/i.test(message)) {
        progress.value = Math.max(progress.value, 95);
      }
    }

    // The service accepts metric dimensions and returns an STL for the lower airway.
    async function request(action, params, signal) {
      const url = new URL(API_BASE);
      url.pathname = url.pathname.replace(/create$/, action);
      const options = { method: 'GET' };
      if (action === 'create') {
        options.method = 'POST';
        options.body = new URLSearchParams(params);
        const token = await fetch(Drupal.url('session/token'), { signal });
        if (!token.ok) throw new Error('Unable to authorize generation.');
        options.headers = { 'X-CSRF-Token': await token.text() };
      } else {
        url.search = new URLSearchParams(params);
      }
      const response = await fetch(url, {
        ...options,
        signal,
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',
        referrerPolicy: 'no-referrer',
      });
      if (!response.ok) throw new Error('Model service unavailable.');
      return response;
    }
    async function generate(signal) {
      const { height: h, weight: w } = getGenerationDimensions();
      const key = JSON.stringify([h, w]);
      // Face and upper-airway edits do not change the service inputs.
      if (modelMesh && key === generatedFor) return;
      const { sessionID: id } = await (
        await request('create', { h, w }, signal)
      ).json();
      if (!id) throw new Error('Unable to begin generation.');
      while (true) {
        const { status } = await (
          await request('status', { id }, signal)
        ).json();
        if (
          typeof status !== 'string' ||
          /expired|invalid|error|daemon is not running/i.test(status)
        )
          throw new Error('Generation failed.');
        updateProgress(status);
        if (status === 'Done') break;
        await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS));
      }
      const data = await (
        await request('model', { id }, signal)
      ).arrayBuffer();
      signal.throwIfAborted();
      if (data.byteLength < 84) throw new Error('Empty or truncated STL.');
      const count = new DataView(data).getUint32(80, true);
      if (84 + count * 50 !== data.byteLength) {
        const text = new TextDecoder('utf-8', { fatal: true }).decode(data);
        if (!/^\s*solid\s/.test(text) || !/\bendsolid[^\r\n]*\s*$/.test(text))
          throw new Error('Truncated or malformed STL.');
      }
      const geometry = new STLLoader().parse(data);
      validateGeometry(geometry);
      clearLower();
      modelMesh = new THREE.Mesh(geometry, new THREE.MeshNormalMaterial());
      generatedFor = key;
    }
    function validateGeometry(geometry) {
      const positions = geometry.getAttribute('position');
      if (
        !positions?.count ||
        positions.count % 3 ||
        !positions.array.every(Number.isFinite)
      )
        throw new Error('Invalid surface geometry.');
      const a = new THREE.Vector3();
      const b = new THREE.Vector3();
      const c = new THREE.Vector3();
      for (let i = 0; i < positions.count; i += 3) {
        a.fromBufferAttribute(positions, i);
        b.fromBufferAttribute(positions, i + 1);
        c.fromBufferAttribute(positions, i + 2);
        const area = b.sub(a).cross(c.sub(a)).lengthSq();
        if (!Number.isFinite(area) || area === 0)
          throw new Error('The surface contains an invalid triangle.');
      }
    }
    function initializeViewer() {
      scene = new THREE.Scene();

      camera = new THREE.PerspectiveCamera(45, 1, 0.1, 100000);
      camera.position.set(0, 0, 300);

      renderer = new THREE.WebGLRenderer({
        antialias: true,
        alpha: true,
        preserveDrawingBuffer: false,
      });
      renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
      viewerElement.appendChild(renderer.domElement);

      controls = new OrbitControls(camera, renderer.domElement);
      controls.enableDamping = true;

      scene.add(new THREE.HemisphereLight(0xffffff, 0x333333, 2));
      const keyLight = new THREE.DirectionalLight(0xffffff, 2);
      keyLight.position.set(100, 100, 100);
      scene.add(keyLight);

      resizeViewer();
      renderViewer();
    }

    // Clip only the renderer. The exporter reads the complete mesh.
    function updateCutaway() {
      const axis = part('lung-axis').value;
      const depth = part('lung-depth');
      depth.disabled = !axis;
      part('lung-depth-value').textContent = depth.value + '%';
      depth.setAttribute('aria-valuetext', depth.value + ' percent');
      renderer.clippingPlanes = [];
      if (!axis) return;
      const bounds = new THREE.Box3().setFromObject(previewCamera ? defaultUpperAirwayGroup : scene, true);
      if (bounds.isEmpty()) return;
      const offset = THREE.MathUtils.lerp(
        bounds.max[axis], bounds.min[axis], depth.valueAsNumber / 100,
      );
      const normal = new THREE.Vector3();
      normal[axis] = -1;
      renderer.clippingPlanes = [new THREE.Plane(normal, offset)];
    }

    function loadObject(url) {
      return new Promise((resolve, reject) => {
        new OBJLoader().load(url, resolve, undefined, reject);
      });
    }

    function fitCameraToObject(object) {
      object.updateMatrixWorld(true);
      const box = new THREE.Box3().setFromObject(object);
      const center = box.getCenter(new THREE.Vector3());
      const size = box.getSize(new THREE.Vector3());
      const radius = Math.max(size.length() / 2, 1);

      object.position.set(-center.x, -center.y, -center.z);
      object.updateMatrixWorld(true);
      camera.position.set(0, 0, radius * 2.2);
      camera.near = Math.max(radius / 1000, 0.01);
      camera.far = Math.max(radius * 10, 1000);
      camera.updateProjectionMatrix();
      controls.target.set(0, 0, 0);
      controls.update();
    }

    function findMesh(object) {
      let mesh;
      object.traverse((child) => {
        if (!mesh && child.isMesh) mesh = child;
      });
      return mesh;
    }

    function disposeMainFfdAirways() {
      if (!mainFfdAirwayGroup) return;
      scene.remove(mainFfdAirwayGroup);
      mainFfdAirwayGroup.traverse((child) => {
        child.geometry?.dispose();
        if (child.material) {
          if (Array.isArray(child.material))
            child.material.forEach((material) => material.dispose());
          else child.material.dispose();
        }
      });
      mainFfdAirwayGroup = null;
    }

    function disposeDefaultUpperAirways() {
      if (!defaultUpperAirwayGroup) return;
      scene.remove(defaultUpperAirwayGroup);
      defaultUpperAirwayGroup.traverse((child) => {
        child.geometry?.dispose();
        if (child.material) {
          if (Array.isArray(child.material))
            child.material.forEach((material) => material.dispose());
          else child.material.dispose();
        }
      });
      defaultUpperAirwayGroup = null;
    }

    function positionMainFfdAirways() {
      if (!mainFfdAirwayGroup) return;
      mainFfdAirwayGroup.position.copy(
        defaultModelGroup?.position || new THREE.Vector3(),
      );
      mainFfdAirwayGroup.updateMatrixWorld(true);
    }

    function positionDefaultUpperAirways() {
      if (!defaultUpperAirwayGroup) return;
      defaultUpperAirwayGroup.position.copy(
        defaultModelGroup?.position || new THREE.Vector3(),
      );
      defaultUpperAirwayGroup.updateMatrixWorld(true);
    }

    function acceptFfdUpperAirways() {
      if (!ffdViewerInitialized || ffdModels.length !== 6) return;
      // Snapshot edits so moving a point later cannot change an accepted mesh.
      const group = new THREE.Group();
      for (const model of ffdModels) {
        const copy = model.clone();
        copy.visible = true;
        copy.geometry = model.geometry.clone();
        copy.material = model.material.clone();
        copy.material.wireframe = false;
        group.add(copy);
      }
      disposeDefaultUpperAirways();
      disposeMainFfdAirways();
      group.userData.resolution = resolution.value;
      mainFfdAirwayGroup = group;
      scene.add(group);
      positionMainFfdAirways();
      closeFfdUpperAirways();
      confirmUpperAirway();
      goLower();
    }
    async function loadUpperModels(detail) {
      const directory = detail === 'high' ? 'high/' : '';
      const models = await Promise.all(
        Array.from({ length: 6 }, (_, index) =>
          loadObject(`${basepath}${directory}mod_0${index + 1}.obj`),
        ),
      );
      // Reject incomplete OBJ files even when they end on a valid face.
      const counts = detail === 'high'
        ? [915, 915, 782, 4686, 1056, 264]
        : [152, 152, 104, 144, 140, 48];
      return models.map((model, index) => prepareUpperAirway(model, counts[index]));
    }

    function useDefaultUpperAirways(models) {
      const group = new THREE.Group();
      group.userData.resolution = resolution.value;
      group.add(...models);
      disposeMainFfdAirways();
      disposeDefaultUpperAirways();
      group.name = 'Default upper airways';
      defaultUpperAirwayGroup = group;
      scene.add(defaultUpperAirwayGroup);
      positionDefaultUpperAirways();
    }

    async function loadMorphFace(baseUrl, targetUrls, loadId) {
      const [baseObject, ...targetObjects] = await Promise.all([
        loadObject(baseUrl),
        ...targetUrls.map(loadObject),
      ]);
      const baseMesh = findMesh(baseObject);

      if (!baseMesh)
        throw new Error('The default face model contains no mesh.');

      const basePosition = baseMesh.geometry.getAttribute('position');
      const morphAttributes = targetObjects.map((targetObject, index) => {
        const targetMesh = findMesh(targetObject);
        if (!targetMesh)
          throw new Error(`Face morph target ${index + 1} contains no mesh.`);

        const targetPosition = targetMesh.geometry.getAttribute('position');
        if (!targetPosition || targetPosition.count !== basePosition.count) {
          throw new Error(
            `Face morph target ${index + 1} does not match the base mesh topology.`,
          );
        }
        return targetPosition.clone();
      });

      baseMesh.geometry.morphAttributes.position = morphAttributes;
      baseMesh.geometry.morphTargetsRelative = false;
      baseMesh.updateMorphTargets();
      baseMesh.morphTargetInfluences.fill(0);
      if (loadId !== defaultModelLoadId) return;
      defaultFaceBasePositions = basePosition.array.slice();
      defaultFaceMorphPositions = morphAttributes.map((attribute) =>
        attribute.array.slice(),
      );
      defaultFaceMorphValues = morphAttributes.map(() => 0);
      baseMesh.material = new THREE.MeshNormalMaterial();
      baseMesh.geometry.computeVertexNormals();

      return { object: baseObject, mesh: baseMesh };
    }

    function setDefaultMorphValue(index, value) {
      if (
        !defaultFaceMesh ||
        !defaultFaceBasePositions ||
        !defaultFaceMorphPositions[index]
      )
        return;

      const numericValue = Number(value);
      const influence =
        index === 4
          ? (Math.max(
              18,
              Math.min(70, Number.isFinite(numericValue) ? numericValue : 20),
            ) -
              18) /
            52
          : Math.max(
              0,
              Math.min(100, Number.isFinite(numericValue) ? numericValue : 0),
            ) / 100;
      defaultFaceMorphValues[index] = influence;
      defaultFaceMesh.morphTargetInfluences.fill(0);

      const positions = defaultFaceMesh.geometry.getAttribute('position').array;
      for (let vertexIndex = 0; vertexIndex < positions.length; vertexIndex++) {
        let position = defaultFaceBasePositions[vertexIndex];
        for (
          let morphIndex = 0;
          morphIndex < defaultFaceMorphPositions.length;
          morphIndex++
        ) {
          position +=
            (defaultFaceMorphPositions[morphIndex][vertexIndex] -
              defaultFaceBasePositions[vertexIndex]) *
            defaultFaceMorphValues[morphIndex];
        }
        positions[vertexIndex] = position;
      }
      defaultFaceMesh.geometry.getAttribute('position').needsUpdate = true;
      defaultFaceMesh.geometry.computeVertexNormals();
      defaultFaceMesh.geometry.getAttribute('normal').needsUpdate = true;
      if (part('lung-axis').value) updateCutaway();
    }

    async function loadDefaultModel() {
      return loadBaseModel(baseModelSelect?.value || 'male-closed');
    }

    const BASE_MODEL_CONFIGS = {
      'male-closed': {
        label: 'Male Closed Mouth',
        base: 'FACE_LIBRARY_CLOSED/DEFAULT/M_DF_18/M_DF_18.obj',
        races: [
          'AFRICAN/M_AF_18/M_AF_18.obj',
          'EAST_ASIAN/M_EA_18/M_EA_18.obj',
          'EUROPEAN/M_EU_18/M_EU_18.obj',
          'SOUTH_ASIAN/M_SA_18/M_SA_18.obj',
        ],
        age: 'FACE_LIBRARY_CLOSED/DEFAULT/M_DF_70/M_DF_70.obj',
      },
      'female-closed': {
        label: 'Female Closed Mouth',
        base: 'FACE_LIBRARY_CLOSED/DEFAULT/F_DF_18/F_DF_18.obj',
        races: [
          'AFRICAN/F_AF_18/F_AF_18.obj',
          'EAST_ASIAN/F_EA_18/F_EA_18.obj',
          'EUROPEAN/F_EU_18/F_EU_18.obj',
          'SOUTH_ASIAN/F_SA_18/F_SA_18.obj',
        ],
        age: 'FACE_LIBRARY_CLOSED/DEFAULT/F_DF_70/F_DF_70.obj',
      },
      'male-open': {
        label: 'Male Open Mouth',
        base: 'FACE_LIBRARY_OPEN/DEFAULT/M_DF_18/M_DF_18.obj',
        races: [
          'AFRICAN/M_AF_18/M_AF_18.obj',
          'EAST_ASIAN/M_EA_18/M_EA_18.obj',
          'EUROPEAN/M_EU_18/M_EU_18.obj',
          'SOUTH_ASIAN/M_SA_18/M_SA_18.obj',
        ],
        age: 'FACE_LIBRARY_OPEN/DEFAULT/M_DF_70/M_DF_70.obj',
      },
      'female-open': {
        label: 'Female Open Mouth',
        base: 'FACE_LIBRARY_OPEN/DEFAULT/F_DF_18/F_DF_18.obj',
        races: [
          'AFRICAN/F_AF_18/F_AF_18.obj',
          'EAST_ASIAN/F_EA_18/F_EA_18.obj',
          'EUROPEAN/F_EU_18/F_EU_18.obj',
          'SOUTH_ASIAN/F_SA_18/F_SA_18.obj',
        ],
        age: 'FACE_LIBRARY_OPEN/DEFAULT/F_DF_70/F_DF_70.obj',
      },
    };

    function disposeDefaultModel() {
      if (!defaultModelGroup) return;
      scene.remove(defaultModelGroup);
      defaultModelGroup.traverse((child) => {
        if (child.geometry) child.geometry.dispose();
        if (child.material) {
          if (Array.isArray(child.material))
            child.material.forEach((material) => material.dispose());
          else child.material.dispose();
        }
      });
      defaultModelGroup = null;
      defaultFaceMesh = null;
      defaultFaceBasePositions = null;
      defaultFaceMorphPositions = null;
      defaultFaceMorphValues = [];
    }

    function applyCurrentMorphValues() {
      root.querySelectorAll('[data-morph-index]').forEach((control) => {
        setDefaultMorphValue(Number(control.dataset.morphIndex), control.value);
      });
    }

    async function loadBaseModel(modelKey) {
      const config =
        BASE_MODEL_CONFIGS[modelKey] || BASE_MODEL_CONFIGS['male-closed'];
      useFfdButton.disabled = true;
      const loadId = ++defaultModelLoadId;
      setStatus(`Loading ${config.label}...`);
      disposeDefaultModel();

      try {
        const root = `${basepath}models/OBJ/`;
        const faceResult = await loadMorphFace(
          `${root}${config.base}`,
          config.races
            .map((path) => `${root}${config.base.split('/')[0]}/${path}`)
            .concat(`${root}${config.age}`),
          loadId,
        );
        if (loadId !== defaultModelLoadId) return;

        defaultModelGroup = new THREE.Group();
        defaultFaceMesh = faceResult.mesh;
        defaultModelGroup.add(faceResult.object);
        scene.add(defaultModelGroup);
        fitCameraToObject(defaultModelGroup);
        positionMainFfdAirways();
        positionDefaultUpperAirways();
        updateCutaway();
        applyCurrentMorphValues();
        useFfdButton.disabled = false;
        setStatus(`${config.label} ready.`);
      } catch (error) {
        if (loadId !== defaultModelLoadId) return;
        console.warn('Default model assets could not be loaded:', error);
        setStatus(`Unable to load ${config.label}.`, 'error');
      }
    }

    function resizeViewer() {
      if (!renderer || !camera) return;
      const width = viewerElement.clientWidth || 1;
      const height = viewerElement.clientHeight || 1;
      camera.aspect = width / height;
      camera.updateProjectionMatrix();
      renderer.setSize(width, height, false);
    }

    function renderViewer() {
      if (lifetime.signal.aborted) return;
      animationFrame = requestAnimationFrame(renderViewer);
      if (part('lung-model-app').hidden) return;
      controls?.update();
      controls.autoRotate = isAutorotating;
      renderer?.render(scene, camera);
    }

    let generatedFor;
    let running = false;
    function clearLower() {
      if (!modelMesh) return;
      scene.remove(modelMesh);
      modelMesh.geometry.dispose();
      modelMesh.material.dispose();
      modelMesh = null;
    }
    function confirmUpperAirway() {
      resetModelButton.hidden = false;
      updateCutaway();
      showLowerAirwayResults(false);
      const upper = mainFfdAirwayGroup || defaultUpperAirwayGroup;
      const detail = upper.userData.resolution === 'high' ? 'High' : 'Low';
      const source = mainFfdAirwayGroup ? 'editor' : 'default model';
      part('lung-selected-upper').textContent = detail + ' resolution, ' + source;
      setStatus(detail + '-resolution upper airway selected.');
    }
    function goLower() {
      part('lung-tab-lower').click();
      part('lung-height').focus();
    }

    // Inspect the original airway without the head obscuring it. Restore the
    // user's camera when leaving the tab, without changing the export mesh.
    let previewCamera;
    function showUpperPreview(show) {
      if (show === Boolean(previewCamera)) return;
      if (defaultModelGroup) defaultModelGroup.visible = !show;
      if (modelMesh) modelMesh.visible = !show;
      part('lung-upper-review').hidden = !show;
      useDefaultUpperButton.hidden = show;
      if (show) {
        previewCamera = { position: camera.position.clone(), target: controls.target.clone() };
        const box = new THREE.Box3().setFromObject(defaultUpperAirwayGroup, true);
        box.getCenter(controls.target);
        const radius = box.getSize(new THREE.Vector3()).length() / 2;
        const distance = radius / Math.sin(THREE.MathUtils.degToRad(camera.fov / 2));
        camera.position.copy(controls.target);
        camera.position.x += distance / Math.min(1, camera.aspect);
        part('lung-upper-summary').textContent =
          part('lung-selected-upper').textContent + '. Rotate or zoom to inspect all six parts.';
      } else {
        camera.position.copy(previewCamera.position);
        controls.target.copy(previewCamera.target);
        previewCamera = null;
      }
      controls.update();
      updateCutaway();
    }

    function resetGeneratedModel() {
      showUpperPreview(false);
      resetModelButton.hidden = true;
      clearLower();
      disposeDefaultUpperAirways();
      disposeMainFfdAirways();
      part('lung-selected-upper').textContent = 'Choose an upper airway';
      part('lung-axis').value = '';
      part('lung-depth').value = '50';
      updateCutaway();
      setAutorotation(false);
      setOrbitControls(true);
      transparencySlider.value = '0';
      setTransparency(0);
      showLowerAirwayResults(false);
      part('lung-tab-model').click();
      baseModelSelect.focus();
      setStatus('Choose an upper airway to generate a new surface.');
    }
    function reviewDimensions() {
      const upper = mainFfdAirwayGroup || defaultUpperAirwayGroup;
      if (!upper) {
        part('lung-tab-upper').click();
        useDefaultUpperButton.focus();
        setStatus('Select an upper airway first.', 'error');
        return;
      }
      for (const id of ['lung-height', 'lung-weight']) {
        const input = part(id);
        if (!input.reportValidity()) {
          showLowerAirwayResults(false);
          input.focus();
          return;
        }
      }
      const { height, weight } = getGenerationDimensions();
      if (height < 0.5 || height > 3 || weight < 5 || weight > 500) {
        showLowerAirwayResults(false);
        const badHeight = height < 0.5 || height > 3;
        setStatus(badHeight
          ? 'Enter a height between 0.5 and 3 meters (about 1.65 to 9.84 feet).'
          : 'Enter a weight between 5 and 500 kilograms (about 11.03 to 1,102 pounds).', 'error');
        part(badHeight ? 'lung-height' : 'lung-weight').focus();
        return;
      }
      return { height, weight };
    }

    async function finish(download) {
      if (running || !reviewDimensions()) return;
      const upper = mainFfdAirwayGroup || defaultUpperAirwayGroup;
      running = true;
      let focusTarget = part(download ? 'lung-save-surface' : 'lung-view-surface');
      const app = part('lung-model-app');
      app.inert = true;
      setProgressVisible(true);
      progress.value = 0;
      setStatus('Generating surface…');
      try {
        await generate(
          AbortSignal.any([lifetime.signal, AbortSignal.timeout(600000)]),
        );
        // Remove the preview centering offset, retaining the anatomical transforms.
        const surface = new THREE.Group();
        const snapshot = upper.clone();
        snapshot.position.set(0, 0, 0);
        const lower = modelMesh.clone();
        lower.position.set(0, 0, 0);
        surface.add(snapshot, lower);
        surface.updateMatrixWorld(true);
        let triangles = 0;
        surface.traverse((node) => {
          if (!node.isMesh) return;
          validateGeometry(node.geometry);
          triangles += node.geometry.getAttribute('position').count / 3;
        });
        const lowerCount = lower.geometry.getAttribute('position').count / 3;
        const count = (value) => value.toLocaleString('en-US');
        part('lung-mesh-summary').textContent =
          `Surface triangles: ${count(triangles)} total (${count(triangles - lowerCount)} upper, ${count(lowerCount)} lower).`;
        if (download) {
          const data = new STLExporter().parse(surface, { binary: true });
          const link = document.createElement('a');
          link.href = URL.createObjectURL(
            new Blob([data], { type: 'model/stl' }),
          );
          link.download = 'respiratory-model.stl';
          link.click();
          setTimeout(() => URL.revokeObjectURL(link.href), 60000);
          setStatus('STL download started.');
        } else {
          modelMesh.position.copy(upper.position);
          scene.add(modelMesh);
          updateCutaway();
          const box = new THREE.Box3().setFromObject(surface);
          controls.target
            .copy(box.getCenter(new THREE.Vector3()))
            .add(upper.position);
          camera.position.copy(controls.target);
          camera.position.z += box.getSize(new THREE.Vector3()).length() * 1.5;
          controls.update();
          focusTarget = viewerElement;
          setStatus(
            'Surface ready. Use the camera controls to inspect the model.',
          );
        }
      } catch (error) {
        setStatus(
          'The EPA service did not return a usable surface. Try again later.',
          'error',
        );
      } finally {
        app.inert = false;
        running = false;
        setProgressVisible(false);
        focusTarget.focus();
      }
    }
    function setAutorotation(enabled) {
      isAutorotating = enabled;
      autorotateButton.setAttribute('aria-pressed', String(enabled));
    }

    function setOrbitControls(enabled) {
      isOrbitEnabled = enabled;
      controls.enabled = enabled;
      orbitButton.setAttribute('aria-pressed', String(enabled));
    }

    function setTransparency(value) {
      const transparencyValue = part('lung-transparency-value');
      if (transparencyValue) transparencyValue.textContent = value + '%';
      const opacity = 1 - Number(value) / 100;
      [modelMesh, defaultFaceMesh].forEach((mesh) => {
        if (!mesh?.material) return;
        mesh.material.transparent = opacity < 1;
        mesh.material.opacity = opacity;
        mesh.material.needsUpdate = true;
      });
    }

    function updateSelectedModelOptions() {
      const selectedBase = part('lung-selected-base');
      const selectedRace = part('lung-selected-race');
      const selectedAge = part('lung-selected-age');
      if (selectedBase && baseModelSelect) {
        selectedBase.textContent =
          baseModelSelect.options[baseModelSelect.selectedIndex].textContent;
      }
      if (selectedRace) {
        const controls = ['african', 'east-asian', 'european', 'south-asian'];
        Array.from(selectedRace.children).forEach((row, index) => {
          const input = part('lung-' + controls[index]);
          row.textContent =
            input.labels[0].textContent + ' ' + input.value + '%';
        });
      }
      if (selectedAge)
        selectedAge.textContent = part('lung-age')?.value || '20';
    }

    function showLowerAirwayResults(show) {
      if (lowerOptions) lowerOptions.hidden = show;
      if (lowerResults) lowerResults.hidden = !show;
    }

    function getGenerationDimensions() {
      const enteredHeight = Number(part('lung-height')?.value);
      const enteredWeight = Number(part('lung-weight')?.value);
      const heightUnit =
        root.querySelector("input[data-unit='height-unit']:checked")?.value ||
        'ft';
      const weightUnit =
        root.querySelector("input[data-unit='weight-unit']:checked")?.value ||
        'lb';
      const height =
        heightUnit === 'ft' ? enteredHeight * 0.3048 : enteredHeight;
      const weight =
        weightUnit === 'lb' ? enteredWeight * 0.45359237 : enteredWeight;
      return { height, weight };
    }

    function initializeUnitRadios() {
      heightUnitRadios.forEach((radio) =>
        radio.addEventListener('change', (event) => {
          if (!event.target.checked) return;
          const heightInput = part('lung-height');
          const currentHeight = Number(heightInput?.value);
          if (!heightInput?.value || !Number.isFinite(currentHeight)) return;
          heightInput.value = (
            event.target.value === 'm'
              ? currentHeight * 0.3048
              : currentHeight / 0.3048
          ).toFixed(6);
        }),
      );

      weightUnitRadios.forEach((radio) =>
        radio.addEventListener('change', (event) => {
          if (!event.target.checked) return;
          const weightInput = part('lung-weight');
          const currentWeight = Number(weightInput?.value);
          if (!weightInput?.value || !Number.isFinite(currentWeight)) return;
          weightInput.value = (
            event.target.value === 'kg'
              ? currentWeight * 0.45359237
              : currentWeight / 0.45359237
          ).toFixed(6);
        }),
      );
    }

    function initializeTabs() {
      tabs = [
        part('lung-tab-model'),
        part('lung-tab-upper'),
        part('lung-tab-lower'),
      ];
      tabPanels = [
        part('lung-panel-model'),
        part('lung-panel-upper'),
        part('lung-panel-lower'),
      ];
      const selectTab = (selectedIndex) => {
        if (selectedIndex !== 1) showUpperPreview(false);
        tabs.forEach((tab, tabIndex) => {
          const selected = selectedIndex === tabIndex;
          tab?.setAttribute('aria-selected', String(selected));
          tab?.setAttribute('tabindex', selected ? '0' : '-1');
          if (tabPanels[tabIndex]) tabPanels[tabIndex].hidden = !selected;
        });
      };
      tabs.forEach((tab, index) => {
        tab?.addEventListener('click', () => selectTab(index));
        tab?.addEventListener('keydown', (event) => {
          if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key))
            return;
          event.preventDefault();
          const nextIndex =
            event.key === 'Home'
              ? 0
              : event.key === 'End'
                ? tabs.length - 1
                : (index +
                    (event.key === 'ArrowRight' ? 1 : -1) +
                    tabs.length) %
                  tabs.length;
          selectTab(nextIndex);
          tabs[nextIndex]?.focus();
        });
      });
      selectTab(
        Math.max(
          0,
          tabs.findIndex(
            (tab) => tab?.getAttribute('aria-selected') === 'true',
          ),
        ),
      );
    }

    async function chooseUpperAirway(edit) {
      const detail = resolution.value;
      const app = part('lung-model-app');
      app.inert = true;
      setStatus('Loading ' + detail + '-resolution upper airway…');
      try {
        const models = (edit && drafts.get(detail)) || await loadUpperModels(detail);
        if (lifetime.signal.aborted) return;
        app.inert = false;
        if (!edit) {
          useDefaultUpperAirways(models);
          confirmUpperAirway();
          showUpperPreview(true);
          part('lung-continue').focus();
          return;
        }

        showUpperPreview(false);
        drafts.set(detail, models);
        app.hidden = true;
        part('lung-ffd-page').hidden = false;
        initializeFfdViewer();
        resizeFfdViewer();
        if (ffdModels !== models) {
          ffdScene.remove(...ffdModels);
          ffdModels = models;
          ffdScene.add(...models);
          await updateFfdLattice();
        }
        if (part('lung-ffd-page').hidden || lifetime.signal.aborted) return;
        refreshEditorFace();
        updateEditorView();
        fitFfdCamera();
        part('lung-ffd-back').focus();
        setStatus('Editor ready. Select points to move.');
      } catch {
        app.hidden = false;
        part('lung-ffd-page').hidden = true;
        app.inert = false;
        resolution.focus();
        setStatus(
          'Unable to load this upper airway. Retry or choose another resolution.',
          'error',
        );
      } finally {
        app.inert = false;
      }
    }

    function closeFfdUpperAirways() {
      const app = part('lung-model-app');
      const ffdPage = part('lung-ffd-page');
      if (ffdPage) ffdPage.hidden = true;
      if (app) app.hidden = false;
      useFfdButton.focus();
    }

    function renderFfdViewer() {
      if (lifetime.signal.aborted) return;
      ffdAnimationFrame = requestAnimationFrame(renderFfdViewer);
      if (part('lung-ffd-page').hidden) return;
      ffdControls?.update();
      ffdRenderer?.render(ffdScene, ffdCamera);
    }

    function resizeFfdViewer() {
      if (!ffdRenderer || !ffdCamera) return;
      const viewer = part('lung-ffd-mrz');
      const bounds = viewer?.getBoundingClientRect();
      const width = Math.max(Math.floor(bounds?.width || 1), 1);
      const height = Math.max(Math.floor(bounds?.height || 750), 1);
      ffdCamera.aspect = width / height;
      ffdCamera.updateProjectionMatrix();
      ffdRenderer.setSize(width, height, false);
      ffdRenderer.domElement.style.display = 'block';
      ffdRenderer.domElement.style.width = '100%';
      ffdRenderer.domElement.style.height = '100%';
    }

    function fitFfdCamera() {
      const box = new THREE.Box3();
      for (const mesh of [ffdFaceModel, ...ffdModels]) {
        if (mesh?.visible) box.expandByObject(mesh, true);
      }
      if (box.isEmpty()) return;
      const center = box.getCenter(new THREE.Vector3());
      const size = box.getSize(new THREE.Vector3());
      const radius = Math.max(size.length() / 2, 1);
      const distance = radius / Math.sin(THREE.MathUtils.degToRad(ffdCamera.fov / 2));
      ffdCamera.position.set(center.x + distance / Math.min(1, ffdCamera.aspect), center.y, center.z);
      ffdCamera.near = Math.max(radius / 1000, 0.01);
      ffdCamera.far = Math.max(radius * 10, 1000);
      ffdCamera.updateProjectionMatrix();
      ffdControls.target.copy(center);
      ffdControls.update();
    }

    function attachFfdTransformControls() {
      if (!ffdTransformControls || !ffdModels.length) return;
      const selectedModel = ffdModels[ffdSelectedModel - 1];
      if (!selectedModel) return;
      const target = ffdLatticeMesh || selectedModel;
      if (!ffdScene || !target.parent || !ffdScene.getObjectById(target.id))
        return;
      clearFfdControlPointSelection();
      ffdTransformControls.detach();
      ffdTransformControls.attach(target);
    }

    function updateEditorView() {
      const isolated = part('lung-ffd-isolate').checked;
      const wireframe = part('lung-ffd-wireframe').checked;
      const face = part('lung-ffd-face');
      face.disabled = isolated;
      part('lung-ffd-transparency').disabled = isolated || !face.checked;
      if (ffdFaceModel) ffdFaceModel.visible = !isolated && face.checked;
      ffdModels.forEach((model, index) => {
        model.visible = !isolated || index === ffdSelectedModel - 1;
        model.material.wireframe = wireframe;
      });
    }

    function setFfdTransparency(value) {
      const opacity = 1 - Number(value) / 100;
      const meshes = [];
      ffdFaceModel?.traverse((node) => {
        if (node.isMesh) meshes.push(node);
      });
      meshes.forEach((mesh) => {
        const materials = Array.isArray(mesh.material)
          ? mesh.material
          : [mesh.material];
        materials.forEach((material) => {
          material.transparent = opacity < 1;
          material.opacity = opacity;
          material.needsUpdate = true;
        });
      });
    }

    // Restore the actual vertices, including the original undeformed positions.
    // Recalculating from rounded control points can change an exported surface.
    const edits = [];
    let editIndex = -1;

    function updateHistoryButtons() {
      part('lung-undo').disabled = editIndex <= 0;
      part('lung-redo').disabled = editIndex >= edits.length - 1;
    }

    function updatePointLabels() {
      const options = part('lung-points').options;
      const position = new THREE.Vector3();
      ffdControlPoints.forEach((point, index) => {
        const coordinates = point.getWorldPosition(position).toArray()
          .map((value) => value.toFixed(1)).join(', ');
        options[index].text = 'Point ' + (index + 1) + ' (' + coordinates + ')';
      });
    }

    function recordEdit() {
      const model = ffdModels[ffdSelectedModel - 1];
      if (!model || !ffdLatticeMesh || !part('lung-points').options.length) return;
      ffdLatticeMesh.updateMatrix();
      edits.splice(editIndex + 1);
      edits.push({
        transform: ffdLatticeMesh.matrix.clone(),
        lattice: ffdLatticeGeometry.attributes.position.array.slice(),
        vertices: model.geometry.attributes.position.array.slice(),
      });
      if (edits.length > 21) edits.shift();
      editIndex = edits.length - 1;
      updatePointLabels();
      updateHistoryButtons();
    }

    function restoreEdit(step) {
      const edit = edits[editIndex + step];
      if (!edit || ffdTransformControls.dragging) return;
      editIndex += step;
      const selected = [...ffdSelectedControlPoints];
      clearFfdControlPointSelection();
      edit.transform.decompose(
        ffdLatticeMesh.position, ffdLatticeMesh.quaternion, ffdLatticeMesh.scale,
      );
      const model = ffdModels[ffdSelectedModel - 1];
      for (const [geometry, positions] of [
        [ffdLatticeGeometry, edit.lattice],
        [model.geometry, edit.vertices],
      ]) {
        geometry.attributes.position.array.set(positions);
        geometry.attributes.position.needsUpdate = true;
        geometry.computeVertexNormals();
        geometry.computeBoundingSphere();
        geometry.computeBoundingBox();
      }
      syncFfdControlPointsFromLattice();
      if (selected.length) setFfdControlPointSelection(selected);
      else attachFfdTransformControls();
      updatePointLabels();
      updateHistoryButtons();
      const button = part(step < 0 ? 'lung-undo' : 'lung-redo');
      if (button.disabled) part(step < 0 ? 'lung-redo' : 'lung-undo').focus();
      setStatus(step < 0 ? 'Airway edit undone.' : 'Airway edit restored.');
    }

    async function updateFfdLattice() {
      edits.length = 0;
      editIndex = -1;
      updateHistoryButtons();
      part('lung-ffd-accept').disabled = true;
      part('lung-move').disabled = true;
      const buildId = ++ffdLatticeBuildId;
      setStatus('Preparing control points…');
      ffdTransformControls?.detach();
      clearFfdControlPointSelection();
      part('lung-points').replaceChildren();
      for (const item of [ffdLatticeMesh, ...ffdControlPoints]) {
        if (!item) continue;
        ffdScene.remove(item);
        item.geometry.dispose();
        item.material.dispose();
      }
      ffdControlPoints = [];
      ffdLatticeMesh = null;
      ffdLatticeGeometry = null;
      ffdDeformationData = [];
      const selectedModel = ffdModels[ffdSelectedModel - 1];
      if (!selectedModel) return;

      const count = selectedModel.geometry.attributes.position.count / 3;
      part('lung-editor-resolution').textContent =
        (resolution.value === 'high' ? 'High' : 'Low') + ' resolution · ' +
        count.toLocaleString('en-US') + ' triangles in this part';
      const box = new THREE.Box3().setFromObject(selectedModel);
      const divisions = Math.max(
        1,
        Number(part('lung-ffd-divisions')?.value) || 1,
      );
      const size = box.getSize(new THREE.Vector3()).multiplyScalar(1.1);
      const center = box.getCenter(new THREE.Vector3());
      const geometry = new THREE.BoxGeometry(
        size.x,
        size.y,
        size.z,
        divisions,
        divisions,
        divisions,
      );
      geometry.translate(center.x, center.y, center.z);
      ffdLatticeGeometry = geometry;
      ffdLatticeMesh = new THREE.Mesh(
        geometry,
        new THREE.MeshBasicMaterial({ color: 0x333333, wireframe: true }),
      );
      ffdScene.add(ffdLatticeMesh);

      const positionAttribute = geometry.getAttribute('position');
      for (let index = 0; index < positionAttribute.count; index += 1) {
        const point = new THREE.Mesh(
          new THREE.SphereGeometry(Math.max(size.length() * 0.012, 1), 12, 8),
          new THREE.MeshStandardMaterial({ color: 0x777777 }),
        );
        point.position.fromBufferAttribute(positionAttribute, index);
        point.userData.vertexIndex = index;
        point.visible = ffdLatticeMesh.visible;
        ffdControlPoints.push(point);
        ffdScene.add(point);
      }

      await prepareFfdDeformation(selectedModel, center, size, buildId);
      if (buildId !== ffdLatticeBuildId) return;
      attachFfdTransformControls();
      part('lung-points').replaceChildren(
        ...ffdControlPoints.map((point, index) => new Option('', index)),
      );
      part('lung-ffd-accept').disabled = false;
      part('lung-move').disabled = false;
      recordEdit();
      setStatus('Control points ready. Select one or more points to move.');
    }

    // The supplied deformation algorithm weights each vertex against the lattice.
    function getFfdTriangles(geometry) {
      const position = geometry.getAttribute('position');
      const index = geometry.getIndex();
      const trianglesByVertex = Array.from(
        { length: position.count },
        () => [],
      );
      for (
        let face = 0;
        face < (index ? index.count : position.count) / 3;
        face += 1
      ) {
        const offset = face * 3;
        const vertexIndices = [0, 1, 2].map((part) => {
          const vertexIndex = index ? index.getX(offset + part) : offset + part;
          return vertexIndex;
        });
        const vertices = vertexIndices.map((vertexIndex) =>
          new THREE.Vector3().fromBufferAttribute(position, vertexIndex),
        );
        trianglesByVertex[vertexIndices[0]].push([
          vertices[0],
          vertices[1],
          vertices[2],
        ]);
        trianglesByVertex[vertexIndices[1]].push([
          vertices[1],
          vertices[2],
          vertices[0],
        ]);
        trianglesByVertex[vertexIndices[2]].push([
          vertices[2],
          vertices[0],
          vertices[1],
        ]);
      }
      return trianglesByVertex;
    }

    function calculateFfdWeight(vertex, boundaryVertex, triangles) {
      let weight = 0;
      triangles.forEach((triangle) => {
        const vectors = triangle.map((point) =>
          point.clone().sub(vertex).normalize(),
        );
        const angle = (first, second) =>
          Math.acos(THREE.MathUtils.clamp(first.dot(second), -1, 1));
        const a = angle(vectors[1], vectors[2]);
        const b = angle(vectors[0], vectors[1]);
        const c = angle(vectors[2], vectors[0]);
        const cross01 = vectors[0].clone().cross(vectors[1]);
        const normal = vectors[1].clone().cross(vectors[2]).normalize();
        const cross20 = vectors[2].clone().cross(vectors[0]);
        weight +=
          (a +
            (cross01.dot(normal) * b) / Math.max(cross01.length(), 1e-8) +
            (cross20.dot(normal) * c) / Math.max(cross20.length(), 1e-8)) /
          Math.max(vectors[0].dot(normal) * 2, 1e-8);
      });
      return weight / Math.max(vertex.distanceTo(boundaryVertex), 1e-8);
    }

    async function prepareFfdDeformation(mesh, center, size, buildId) {
      mesh.updateWorldMatrix(true, false);
      const trianglesByVertex = getFfdTriangles(ffdLatticeGeometry);
      const latticeVertices = [];
      for (
        let index = 0;
        index < ffdLatticeGeometry.getAttribute('position').count;
        index += 1
      ) {
        latticeVertices.push(
          new THREE.Vector3().fromBufferAttribute(
            ffdLatticeGeometry.getAttribute('position'),
            index,
          ),
        );
      }
      const position = mesh.geometry.getAttribute('position');
      const box = new THREE.Box3().setFromCenterAndSize(center, size);
      for (let index = 0; index < position.count; index += 1) {
        if (buildId !== ffdLatticeBuildId) return;
        const originalWorld = mesh.localToWorld(
          new THREE.Vector3().fromBufferAttribute(position, index),
        );
        if (!box.containsPoint(originalWorld)) {
          ffdDeformationData.push(null);
        } else {
          const weights = latticeVertices.map((boundaryVertex, boundaryIndex) =>
            calculateFfdWeight(
              originalWorld,
              boundaryVertex,
              trianglesByVertex[boundaryIndex],
            ),
          );
          const sum = weights.reduce((total, value) => total + value, 0);
          ffdDeformationData.push({
            mesh,
            vertexIndex: index,
            weights: weights.map((value) => value / Math.max(sum, 1e-8)),
          });
        }
        if (index % 100 === 99) {
          await new Promise((resolve) => setTimeout(resolve, 0));
        }
      }
    }

    function updateFfdDeformedGeometry() {
      // Selected points are reparented while dragging. Use world coordinates
      // so keyboard and pointer changes deform the same vertices.
      const latticeVertices = ffdControlPoints.map((point) =>
        point.getWorldPosition(new THREE.Vector3()),
      );
      ffdDeformationData.forEach((data) => {
        if (!data) return;
        const worldPosition = new THREE.Vector3();
        data.weights.forEach((weight, index) =>
          worldPosition.add(
            latticeVertices[index].clone().multiplyScalar(weight),
          ),
        );
        const localPosition = data.mesh.worldToLocal(worldPosition);
        data.mesh.geometry
          .getAttribute('position')
          .setXYZ(
            data.vertexIndex,
            localPosition.x,
            localPosition.y,
            localPosition.z,
          );
        data.mesh.geometry.getAttribute('position').needsUpdate = true;
      });
      const mesh = ffdModels[ffdSelectedModel - 1];
      if (mesh) {
        mesh.geometry.computeVertexNormals();
        const normalAttribute = mesh.geometry.getAttribute('normal');
        if (normalAttribute) normalAttribute.needsUpdate = true;
      }
    }

    function syncFfdControlPointsFromLattice() {
      if (!ffdLatticeMesh || !ffdLatticeGeometry) return;
      const position = ffdLatticeGeometry.getAttribute('position');
      ffdControlPoints.forEach((point, index) => {
        const worldPosition = new THREE.Vector3().fromBufferAttribute(
          position,
          index,
        );
        ffdLatticeMesh.localToWorld(worldPosition);
        point.position.copy(
          point.parent
            ? point.parent.worldToLocal(worldPosition)
            : worldPosition,
        );
      });
    }

    function syncFfdLatticeFromControlPoint(point) {
      if (!ffdLatticeMesh || !ffdLatticeGeometry) return;
      const worldPosition = point.getWorldPosition(new THREE.Vector3());
      const localPosition = ffdLatticeMesh.worldToLocal(worldPosition);
      ffdLatticeGeometry
        .getAttribute('position')
        .setXYZ(
          point.userData.vertexIndex,
          localPosition.x,
          localPosition.y,
          localPosition.z,
        );
      ffdLatticeGeometry.getAttribute('position').needsUpdate = true;
      ffdLatticeGeometry.computeVertexNormals();
    }

    function updateFfdControlPointSelectionAppearance() {
      const selected = new Set(ffdSelectedControlPoints);
      ffdControlPoints.forEach((point) => {
        if (point.material?.color) {
          point.material.color.set(selected.has(point) ? 0xffc107 : 0x777777);
        }
      });
    }

    function clearFfdControlPointSelection() {
      if (ffdSelectionGroup) {
        [...ffdSelectionGroup.children].forEach((point) =>
          ffdScene.attach(point),
        );
        ffdScene.remove(ffdSelectionGroup);
        ffdSelectionGroup = null;
      }
      ffdSelectedControlPoints = [];
      updateFfdControlPointSelectionAppearance();
    }

    function setFfdControlPointSelection(points) {
      clearFfdControlPointSelection();
      if (!points.length) {
        ffdTransformControls.detach();
        return;
      }

      const center = points
        .reduce(
          (sum, point) => sum.add(point.getWorldPosition(new THREE.Vector3())),
          new THREE.Vector3(),
        )
        .multiplyScalar(1 / points.length);
      ffdSelectionGroup = new THREE.Group();
      ffdSelectionGroup.position.copy(center);
      ffdScene.add(ffdSelectionGroup);
      points.forEach((point) => ffdSelectionGroup.attach(point));
      ffdSelectedControlPoints = points;
      updateFfdControlPointSelectionAppearance();
      ffdTransformControls.detach();
      ffdTransformControls.attach(ffdSelectionGroup);
      syncSelection();
    }

    function selectFfdControlPoint(event) {
      if (!ffdRenderer || !ffdCamera || !ffdControlPoints.length) return;
      const bounds = ffdRenderer.domElement.getBoundingClientRect();
      const pointer = new THREE.Vector2(
        ((event.clientX - bounds.left) / bounds.width) * 2 - 1,
        -((event.clientY - bounds.top) / bounds.height) * 2 + 1,
      );
      const raycaster = new THREE.Raycaster();
      raycaster.setFromCamera(pointer, ffdCamera);
      const hit = raycaster.intersectObjects(ffdControlPoints, false)[0];
      if (!hit) return;
      if (!hit.object.parent || !ffdScene.getObjectById(hit.object.id)) return;
      const point = hit.object;
      let selection = event.shiftKey ? [...ffdSelectedControlPoints] : [];
      const selectedIndex = selection.indexOf(point);
      if (event.shiftKey && selectedIndex >= 0) {
        selection.splice(selectedIndex, 1);
      } else {
        selection.push(point);
      }
      setFfdControlPointSelection(selection);
    }

    // Clone the current morphed face without the main camera's centering offset.
    function refreshEditorFace() {
      if (!defaultFaceMesh) return;
      if (ffdFaceModel) {
        ffdScene.remove(ffdFaceModel);
        ffdFaceModel.geometry.dispose();
        ffdFaceModel.material.dispose();
      }
      ffdFaceModel = new THREE.Mesh(
        defaultFaceMesh.geometry.clone(),
        new THREE.MeshNormalMaterial({ side: THREE.DoubleSide }),
      );
      ffdScene.add(ffdFaceModel);
      setFfdTransparency(part('lung-ffd-transparency').value);
    }

    function prepareUpperAirway(object, triangleCount) {
      // The high-resolution mouth and trachea contain several OBJ groups.
      // Keep every triangle in file order in one editable mesh per part.
      const coordinates = new Float32Array(triangleCount * 9);
      let offset = 0;
      object.traverse((node) => {
        if (!node.isMesh) return;
        const positions = node.geometry.attributes.position.array;
        coordinates.set(positions, offset);
        offset += positions.length;
        node.geometry.dispose();
        for (const material of [].concat(node.material)) material.dispose();
      });
      if (offset !== coordinates.length) throw new Error('Incomplete airway part.');
      const geometry = new THREE.BufferGeometry();
      geometry.setAttribute('position', new THREE.BufferAttribute(coordinates, 3));
      validateGeometry(geometry);
      geometry.computeVertexNormals();
      const mesh = new THREE.Mesh(geometry, new THREE.MeshNormalMaterial({
        side: THREE.DoubleSide,
        transparent: true,
        opacity: 0.5,
      }));
      // Preserve the coordinate transform supplied by the respiratory app.
      mesh.position.set(0, -70, 0);
      mesh.rotation.set(-Math.PI / 12, 0, 0);
      return mesh;
    }

    function initializeFfdViewer() {
      if (ffdViewerInitialized) return;
      const viewer = part('lung-ffd-mrz');
      if (!viewer) return;

      ffdScene = new THREE.Scene();
      ffdCamera = new THREE.PerspectiveCamera(50, 1, 0.1, 100000);
      ffdRenderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
      ffdRenderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
      viewer.replaceChildren(ffdRenderer.domElement);
      ffdControls = new OrbitControls(ffdCamera, ffdRenderer.domElement);
      ffdControls.enableDamping = true;
      ffdTransformControls = new TransformControls(
        ffdCamera,
        ffdRenderer.domElement,
      );
      ffdTransformControls.setMode('translate');
      ffdTransformControls.setSize(0.9);
      ffdTransformControls.addEventListener('dragging-changed', (event) => {
        ffdControls.enabled = !event.value;
        if (!event.value && editIndex >= 0) recordEdit();
      });
      ffdTransformControls.addEventListener('objectChange', () => {
        if (ffdSelectedControlPoints.length) {
          ffdSelectedControlPoints.forEach((point) =>
            syncFfdLatticeFromControlPoint(point),
          );
        } else {
          syncFfdControlPointsFromLattice();
        }
        updateFfdDeformedGeometry();
        syncSelection();
      });
      ffdRenderer.domElement.addEventListener(
        'pointerdown',
        selectFfdControlPoint,
      );
      ffdScene.add(ffdTransformControls.getHelper());
      ffdScene.add(new THREE.HemisphereLight(0xffffff, 0x333333, 2));
      const keyLight = new THREE.DirectionalLight(0xffffff, 2);
      keyLight.position.set(100, 100, 100);
      ffdScene.add(keyLight);
      resizeFfdViewer();
      if (typeof ResizeObserver === 'function') {
        observer.observe(viewer);
      }

      ffdViewerInitialized = true;
      renderFfdViewer();
    }

    function initializeFfdPanel() {
      const acceptButton = part('lung-ffd-accept');
      acceptButton?.addEventListener('click', acceptFfdUpperAirways);
      part('lung-ffd-model')?.addEventListener('change', (event) => {
        ffdSelectedModel = Number(event.target.selectedIndex) + 1;
        updateEditorView();
        if (part('lung-ffd-isolate').checked) fitFfdCamera();
        updateFfdLattice();
      });
      part('lung-ffd-face').addEventListener('change', updateEditorView);
      part('lung-ffd-wireframe').addEventListener('change', updateEditorView);
      part('lung-ffd-reset').addEventListener('click', fitFfdCamera);
      part('lung-ffd-isolate').addEventListener('change', () => {
        updateEditorView();
        fitFfdCamera();
      });
      part('lung-ffd-transform')?.addEventListener('change', (event) => {
        if (!ffdTransformControls) return;
        ffdTransformControls.visible = event.target.checked;
        if (event.target.checked) attachFfdTransformControls();
        else ffdTransformControls.detach();
      });
      part('lung-ffd-divisions')?.addEventListener('change', updateFfdLattice);
      part('lung-ffd-transparency')?.addEventListener('input', (event) => {
        setFfdTransparency(event.target.value);
      });
    }

    function initializeMorphControls() {
      const raceIds = [
        'lung-african',
        'lung-east-asian',
        'lung-european',
        'lung-south-asian',
      ];
      const raceControls = raceIds.map((id) => {
        const slider = part(id);
        const numberInput = slider
          ?.closest('.grid-row')
          ?.querySelector('input[type="number"]');
        return { id, slider, numberInput };
      });
      function updateRaceLimits() {
        const total = raceControls.reduce(
          (sum, control) => sum + Number(control.slider.value), 0,
        );
        const remaining = Math.max(0, 100 - total);
        part('lung-remaining').textContent = remaining + '% available';
        for (const { slider, numberInput } of raceControls) {
          const max = String(remaining + Number(slider.value));
          slider.max = max;
          numberInput.max = max;
          slider.setAttribute('aria-valuetext', slider.value + ' percent');
        }
      }

      raceControls.forEach((control, index) => {
        if (!control.slider || !control.numberInput) return;
        const updateRaceValue = (value) => {
          const maximum = Number(control.slider.max);
          const numericValue = Math.max(0, Math.min(maximum, Math.round(Number(value) || 0)));
          control.slider.value = String(numericValue);
          control.numberInput.value = String(numericValue);
          setDefaultMorphValue(
            Number(control.slider.dataset.morphIndex),
            numericValue,
          );
          updateRaceLimits();
          updateSelectedModelOptions();
        };
        control.slider.addEventListener('input', () =>
          updateRaceValue(control.slider.value),
        );
        control.numberInput.addEventListener('input', () =>
          updateRaceValue(control.numberInput.value),
        );
      });
      updateRaceLimits();

      const ageSlider = part('lung-age');
      const ageNumberInput = ageSlider
        ?.closest('.grid-row')
        ?.querySelector('input[type="number"]');
      if (ageSlider && ageNumberInput) {
        const updateAgeValue = (value) => {
          const numericValue = Number(value);
          const age = Number.isFinite(numericValue)
            ? Math.max(18, Math.min(70, numericValue))
            : 20;
          ageSlider.value = String(age);
          ageNumberInput.value = String(age);
          setDefaultMorphValue(Number(ageSlider.dataset.morphIndex), age);
          updateSelectedModelOptions();
        };
        ageSlider.addEventListener('input', () => {
          updateAgeValue(ageSlider.value);
        });
        ageNumberInput.addEventListener('change', () => {
          updateAgeValue(ageNumberInput.value);
        });
      }
    }

    async function initializeApplication() {
      alertBox = part('lung-alert');
      progressPanel = part('lung-progress-panel');
      statusText = part('lung-status');
      progress = part('lung-progress');
      progressText = part('lung-progress-text');
      viewerElement = part('lung-viewer');
      autorotateButton = part('lung-autorotate');
      orbitButton = part('lung-orbit');
      transparencySlider = part('lung-transparency');
      resetModelButton = part('lung-reset-model');
      baseModelSelect = part('lung-base-model');
      heightUnitRadios = root.querySelectorAll(
        "input[data-unit='height-unit']",
      );
      weightUnitRadios = root.querySelectorAll(
        "input[data-unit='weight-unit']",
      );
      useFfdButton = part('lung-use-ffd');
      useDefaultUpperButton = part('lung-use-default-upper');
      lowerOptions = part('lung-lower-options');
      lowerResults = part('lung-lower-results');
      const lowerResultsBack = part('lung-lower-results-back');
      const saveSurfaceButton = part('lung-save-surface');
      const viewSurfaceButton = part('lung-view-surface');
      const ffdBackButton = part('lung-ffd-back');

      const threeModule = await import(`${localModulePath}three.js`);
      const stlModule = await import(`${localModulePath}STLLoader.js`);
      const stlExporterModule = await import(
        `${localModulePath}STLExporter.js`
      );
      const controlsModule = await import(`${localModulePath}OrbitControls.js`);
      const transformControlsModule = await import(
        `${localModulePath}TransformControls.js`
      );
      const objModule = await import(`${localModulePath}OBJLoader.js`);

      if (lifetime.signal.aborted) return;
      THREE = threeModule;
      STLLoader = stlModule.STLLoader;
      STLExporter = stlExporterModule.STLExporter;
      OrbitControls = controlsModule.OrbitControls;
      TransformControls = transformControlsModule.TransformControls;
      OBJLoader = objModule.OBJLoader;

      part('lung-accept').addEventListener('click', () => {
        const dimensions = reviewDimensions();
        if (!dimensions) return;
        const { height, weight } = dimensions;
        part('lung-measurements').textContent =
          'Generator inputs (rounded): ' + height.toFixed(4) + ' m and ' +
          weight.toFixed(4) + ' kg.';
        part('lung-contents').textContent =
          'STL contents: upper airway (' + part('lung-selected-upper').textContent +
          ') and generated lower airway. The face is excluded.';
        part('lung-mesh-summary').textContent = '';
        showLowerAirwayResults(true);
        part('lung-review').focus();
      });
      lowerResultsBack.addEventListener('click', () => {
        showLowerAirwayResults(false);
        part('lung-height').focus();
      });
      saveSurfaceButton.addEventListener('click', () => finish(true));
      viewSurfaceButton.addEventListener('click', () => finish(false));
      autorotateButton.addEventListener('click', () =>
        setAutorotation(!isAutorotating),
      );
      orbitButton.addEventListener('click', () =>
        setOrbitControls(!isOrbitEnabled),
      );
      transparencySlider.addEventListener('input', (event) =>
        setTransparency(event.target.value),
      );
      resetModelButton.addEventListener('click', resetGeneratedModel);
      part('lung-back-model').addEventListener('click', () => {
        part('lung-tab-model').click();
        baseModelSelect.focus();
      });
      part('lung-back-upper').addEventListener('click', () => {
        part('lung-tab-upper').click();
        if (defaultUpperAirwayGroup) {
          resolution.value = defaultUpperAirwayGroup.userData.resolution;
          showUpperPreview(true);
          part('lung-continue').focus();
        } else if (mainFfdAirwayGroup) {
          resolution.value = mainFfdAirwayGroup.userData.resolution;
          useFfdButton.focus();
        } else {
          resolution.focus();
        }
      });
      part('lung-continue').addEventListener('click', goLower);
      resolution.addEventListener('change', () => showUpperPreview(false));
      useDefaultUpperButton.addEventListener('click', () => chooseUpperAirway(false));
      useFfdButton.addEventListener('click', () => chooseUpperAirway(true));
      ffdBackButton.addEventListener('click', closeFfdUpperAirways);
      initializeFfdPanel();
      baseModelSelect.addEventListener('change', () => {
        updateSelectedModelOptions();
        clearLower();
        loadBaseModel(baseModelSelect.value);
      });
      initializeTabs();
      initializeUnitRadios();
      initializeMorphControls();
      updateSelectedModelOptions();
      initializeViewer();
      part('lung-axis').addEventListener('change', updateCutaway);
      part('lung-depth').addEventListener('input', updateCutaway);
      for (const input of lowerOptions.querySelectorAll('input')) {
        input.addEventListener('input', () => {
          if (modelMesh) {
            clearLower();
            updateCutaway();
          }
        });
      }
      observer.observe(viewerElement);
      const points = part('lung-points');
      points.addEventListener('change', () => {
        setFfdControlPointSelection(
          Array.from(
            points.selectedOptions,
            (option) => ffdControlPoints[option.value],
          ),
        );
      });
      part('lung-undo').addEventListener('click', () => restoreEdit(-1));
      part('lung-redo').addEventListener('click', () => restoreEdit(1));
      part('lung-move').addEventListener('click', () => {
        if (!ffdSelectionGroup) {
          points.focus();
          setStatus('Select control points first.', 'error');
          return;
        }
        for (const axis of ['x', 'y', 'z']) {
          if (!Number.isFinite(part('lung-' + axis).valueAsNumber)) {
            part('lung-' + axis).focus();
            return;
          }
        }
        for (const axis of ['x', 'y', 'z'])
          ffdSelectionGroup.position[axis] = part('lung-' + axis).valueAsNumber;
        ffdTransformControls.dispatchEvent({ type: 'objectChange' });
        recordEdit();
        setStatus('Moved selected points.');
      });
      root.querySelectorAll('[data-camera]').forEach((button) =>
        button.addEventListener('click', () => {
          const editor = button.closest('[data-part="lung-ffd-page"]');
          const view = editor ? ffdCamera : camera;
          const orbit = editor ? ffdControls : controls;
          if (!orbit) return;
          const offset = new THREE.Spherical().setFromVector3(
            view.position.clone().sub(orbit.target),
          );
          switch (button.dataset.camera) {
            case 'left':
              offset.theta -= Math.PI / 12;
              break;
            case 'right':
              offset.theta += Math.PI / 12;
              break;
            case 'up':
              offset.phi -= Math.PI / 12;
              break;
            case 'down':
              offset.phi += Math.PI / 12;
              break;
            case 'in':
              offset.radius /= 1.2;
              break;
            case 'out':
              offset.radius *= 1.2;
              break;
          }
          offset.makeSafe();
          view.position.setFromSpherical(offset).add(orbit.target);
          orbit.update();
        }),
      );
      loadDefaultModel();
    }
    function syncSelection() {
      if (!ffdSelectionGroup) return;
      for (const option of part('lung-points').options)
        option.selected = ffdSelectedControlPoints.includes(
          ffdControlPoints[option.value],
        );
      for (const axis of ['x', 'y', 'z'])
        part('lung-' + axis).value = ffdSelectionGroup.position[axis];
    }
    lifetime.signal.addEventListener('abort', () => {
      observer.disconnect();
      ++ffdLatticeBuildId;
      cancelAnimationFrame(animationFrame);
      cancelAnimationFrame(ffdAnimationFrame);
      // Detached drafts still own GPU resources.
      for (const models of drafts.values()) {
        if (models !== ffdModels) ffdScene?.add(...models);
      }
      drafts.clear();
      for (const group of [scene, ffdScene]) {
        group?.traverse((node) => {
          node.geometry?.dispose();
          if (node.material)
            [].concat(node.material).forEach((material) => material.dispose());
        });
      }
      for (const item of [
        controls,
        ffdControls,
        ffdTransformControls,
        renderer,
        ffdRenderer,
      ])
        item?.dispose();
    });
    initializeApplication().catch(() =>
      setStatus(
        '3D initialization failed. Check WebGL support and reload.',
        'error',
      ),
    );
  }
})(Drupal, once, drupalSettings);
