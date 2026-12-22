import { copyFileSync, readFileSync, writeFileSync } from 'node:fs';

// Keep the two viewers on one local Three.js instance without a CDN or import map.
const source = 'node_modules/three';
const output = 'assets/js';
copyFileSync(source + '/LICENSE', output + '/LICENSE.txt');
copyFileSync(source + '/build/three.module.min.js', output + '/three.js');
copyFileSync(source + '/build/three.core.min.js', output + '/three.core.min.js');

for (const addon of [
  'controls/OrbitControls',
  'controls/TransformControls',
  'exporters/STLExporter',
  'loaders/OBJLoader',
  'loaders/STLLoader',
]) {
  const code = readFileSync(source + '/examples/jsm/' + addon + '.js', 'utf8');
  if (!code.includes("from 'three';")) {
    throw new Error('Review upstream imports in ' + addon);
  }
  const local = code.replaceAll("from 'three';", "from './three.js';");
  writeFileSync(output + '/' + addon.split('/')[1] + '.js', local);
}
