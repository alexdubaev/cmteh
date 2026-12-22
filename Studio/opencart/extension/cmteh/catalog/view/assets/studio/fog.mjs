// Fog and lamp light of the V5 night scene, drawn by the graphics card.
// The depth and beam maps are computed once. After that a frame costs the processor a few calls.
// createFog(canvas) returns null when the browser has no hardware graphics: the page then keeps the still photo.
const WIDTH = 400, HEIGHT = 172;
const UNIT = 2043 / 1000;
// Light positions refer to the unscaled photograph (2043 x 770).
const LAMPS = [[1537, 232, 1.15], [1458, 85, .78], [1584, 65, .8], [869, 343, .6], [1056, 237, .37]];

const smooth = (x) => x <= 0 ? 0 : x >= 1 ? 1 : x * x * (3 - 2 * x);

// One periodic noise tile. Each octave wraps on both axes, including its interpolation.
function noiseTile() {
  const tile = new Float32Array(256 * 256);
  let seed = 127;
  const values = Float32Array.from({ length: 128 * 128 }, () => {
    seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
    return seed / 4294967296 - .5;
  });
  for (let n = 8; n <= 128; n *= 2) {
    const step = n / 256, weight = (8 / n) ** .87;
    for (let y = 0; y < 256; y++) {
      const row = Math.floor(y * step);
      const a = row * n, b = ((row + 1) % n) * n;
      const v = smooth(y * step - row);
      for (let x = 0; x < 256; x++) {
        const left = Math.floor(x * step), right = (left + 1) % n;
        const u = smooth(x * step - left);
        tile[y * 256 + x] += weight * ((values[a + left] * (1 - u) + values[a + right] * u) * (1 - v)
          + (values[b + left] * (1 - u) + values[b + right] * u) * v);
      }
    }
  }
  let limit = 0;
  for (const value of tile) limit = Math.max(limit, Math.abs(value));
  return { limit, bytes: Uint8Array.from(tile, (value) => Math.round((value / limit + 1) * 127.5)) };
}

// Fog is integrated in three depth bands: the backlit sky, the beams and the ground.
function depthMaps() {
  const beam = new Float32Array(WIDTH * HEIGHT);
  const depth = new Uint8Array(WIDTH * HEIGHT * 4), tint = new Uint8Array(WIDTH * HEIGHT * 4);
  // Project the headlamp beams once. The inner cone stays focused while its halo
  // spreads out. Sample circular cross sections along each tilted beam axis.
  function cast(sx, sy, slope, reach, spread, power) {
    const cos = 1 / Math.hypot(1, slope), sin = slope * cos;
    for (let x = Math.max(0, Math.floor((sx - reach - 240) / 2)); x < WIDTH && 200 + 2 * x < sx + 12; x++) {
      const dx = sx - (200 + 2 * x);
      for (let y = 0; y < HEIGHT; y++) {
        const dy = y * 2 - sy;
        const along = dx * cos + dy * sin;
        if (along < 0 || along >= reach) continue;
        const offset = Math.abs(dy * cos - dx * sin) / (5 + along * spread);
        if (offset >= 2.6) continue;
        const intensity = power * smooth(along / 6) * smooth((reach - along) / (.67 * reach)) / (1 + .74 * along / reach);
        const i = y * WIDTH + x;
        beam[i] += (1 - beam[i]) * intensity * (.67 * smooth(1 - offset) + .33 * smooth(1 - offset / 2.6));
      }
    }
  }
  // Loader headlights and roof lamps, then the more distant tractor.
  cast(747, 113, .61, 408, .18, 1);
  cast(759, 112, .76, 374, .19, .98);
  cast(713, 41, .28, 332, .165, .94);
  cast(775, 32, .4, 270, .15, .71);
  cast(417, 168, .32, 216, .20, .96);
  cast(433, 167, .44, 196, .20, .81);
  cast(517, 116, .27, 190, .155, .61);
  // Only the foreground machines occlude the backlight. Beyond the loader
  // the same bank of fog passes in front of both the excavator and the sky.
  const ridge = [[0, 244], [355, 244], [377, 213], [392, 183], [409, 177], [412, 162],
    [456, 151], [463, 120], [520, 113], [552, 119], [556, 149], [590, 145], [596, 98],
    [629, 96], [643, 85], [664, 97], [697, 102], [703, 39], [792, 25], [836, 42],
    [844, 101], [884, 121], [1000, 154]];
  let section = 0;
  for (let x = 0; x < WIDTH; x++) {
    const X = 200 + 2 * x;
    while (X > ridge[section + 1][0]) section++;
    const [x1, y1] = ridge[section], [x2, y2] = ridge[section + 1];
    const skyline = y1 + (y2 - y1) * (X - x1) / (x2 - x1);
    const visible = smooth((X - 206) / 218);
    const distance = smooth((X - 828) / 85);
    const left = smooth((546 - X) / 178);
    for (let y = 0; y < HEIGHT; y++) {
      const Y = y * 2, i = y * WIDTH + x, k = i * 4;
      const sky = smooth((skyline - Y + 4) / 22);
      const halo = smooth((Y + 72) / 158);
      const distantFog = (.22 + .16 * halo) * smooth((265 - Y) / 132);
      depth[k] = Math.round(255 * visible * ((1 - distance) * sky * halo * (.78 - .24 * left) + distance * distantFog));
      depth[k + 1] = Math.round(255 * beam[i] * smooth((X - 250) / 135));
      depth[k + 2] = Math.round(255 * visible * smooth((Y - 91) / 135) * smooth((350 - Y) / 58));
      const amber = (1 - distance) * sky * smooth((X - 323) / 350) * .83 + distance * .61 * smooth((237 - Y) / 152);
      const luminance = 1 - .33 * left;
      tint[k] = Math.round((188 + 67 * amber) * luminance);
      tint[k + 1] = Math.round((201 + 9 * amber) * luminance);
      tint[k + 2] = Math.round((215 - 65 * amber) * luminance);
    }
  }
  return { depth, tint };
}

const COVER = 'attribute vec2 at;void main(){gl_Position=vec4(at,0.,1.);}';
const MIST = `precision highp float;
uniform sampler2D tile,depth,tint;
uniform float limit,turn;
uniform vec3 sway;
float noise(float x,float y){return (texture2D(tile,fract((vec2(x,y)+.5)/256.)).r*2.-1.)*limit;}
float smooth1(float x){return smoothstep(0.,1.,x);}
void main(){
  vec2 at=gl_FragCoord.xy/vec2(${WIDTH}.,${HEIGHT}.);
  vec3 band=texture2D(depth,at).rgb;
  if(band.r+band.g+band.b==0.){gl_FragColor=vec4(0.);return;}
  float y=floor(gl_FragCoord.y),u=floor(gl_FragCoord.x)*.46,v=y*.58,lift=sway.x,swell=sway.y;
  // Every translation covers a whole tile at the seam. Vertical currents are periodic too.
  float bend=noise(u-turn,v+lift);
  float roll=noise(u*1.9-turn*2.+71.,v*1.37+swell);
  float far=noise(u-turn+bend*9.,v+roll*10.+lift+83.);
  float near=noise(u*1.38-turn*2.+roll*10.,v*2.3+bend*20.+roll*7.-swell);
  // Combine the moving fog banks with the light scattered towards the viewer.
  float haze=smooth1(.59+.9*far+.32*roll);
  float base=band.r*(.40+.60*haze);
  // A continuous veil carries the denser, slowly drifting folds.
  float bank=smooth1((y-84.+27.*bend+12.*near)/46.);
  float folds=smooth1(.56+.81*near+.58*roll+.26*bend);
  float front=band.b*(.13+bank*(.29+.44*folds));
  float fog=base+front*(1.-base);
  // Fog between a lamp and the camera both scatters its light and veils it.
  float density=smooth1(.58+.59*near+.46*bend+.42*far);
  float scatter=band.g*(.57+.43*density)*(1.-.24*front);
  float opacity=fog+(1.-fog)*scatter;
  vec3 lit=vec3(255.,221.+29.*scatter,148.+74.*scatter)/255.;
  vec3 color=mix(texture2D(tint,at).rgb,lit,scatter/max(opacity,.0001));
  gl_FragColor=vec4(color*opacity,opacity);
}`;
// "view" places the photograph on the canvas like object-fit: cover. x, y: offset, z: scale.
const PLACE = `attribute vec2 at;attribute vec4 box;attribute vec3 gain;
uniform vec3 view;uniform vec2 size;uniform float angle;
varying vec2 spot;varying float power;
void main(){
  spot=at;power=(.68+.05*sin(angle+gain.z))*gain.x+gain.y;
  vec2 p=((box.xy+at*box.zw)*view.z+view.xy)/size;
  gl_Position=vec4(p.x*2.-1.,1.-p.y*2.,0.,1.);
}`;
const GLOW = `precision highp float;varying vec2 spot;varying float power;
void main(){
  float r=length(spot);
  if(r>=1.)discard;
  vec4 a=vec4(255.,235.,184.,power*255.)/255.,b=vec4(255.,190.,92.,power*.43*255.)/255.,c=vec4(254.,165.,68.,0.)/255.;
  vec4 k=r<.24?mix(a,b,r/.24):mix(b,c,(r-.24)/.76);
  gl_FragColor=vec4(k.rgb*k.a,k.a);
}`;
const LAYER = `precision mediump float;uniform sampler2D mist;varying vec2 spot;
void main(){gl_FragColor=texture2D(mist,spot*.5+.5);}`;

export function createFog(canvas) {
  // The browser refuses this context when it would have to imitate a graphics card on the processor.
  const gl = canvas.getContext('webgl', {
    failIfMajorPerformanceCaveat: true, powerPreference: 'low-power', antialias: false, depth: false, stencil: false,
  });
  if (!gl || gl.getShaderPrecisionFormat(gl.FRAGMENT_SHADER, gl.HIGH_FLOAT).precision < 23) return null;
  // Some systems imitate the card without telling. The name gives them away.
  const info = gl.getExtension('WEBGL_debug_renderer_info');
  if (/swiftshader|llvmpipe|softpipe|software|basic render/i.test(gl.getParameter(info ? info.UNMASKED_RENDERER_WEBGL : gl.RENDERER))) return null;

  function program(vertex, fragment) {
    const result = gl.createProgram();
    for (const [type, source] of [[gl.VERTEX_SHADER, vertex], [gl.FRAGMENT_SHADER, fragment]]) {
      const shader = gl.createShader(type);
      gl.shaderSource(shader, source);
      gl.compileShader(shader);
      gl.attachShader(result, shader);
    }
    ['at', 'box', 'gain'].forEach((name, i) => gl.bindAttribLocation(result, i, name));
    gl.linkProgram(result);
    return result;
  }
  const programs = [program(COVER, MIST), program(PLACE, GLOW), program(PLACE, LAYER)];
  if (!programs.every((item) => gl.getProgramParameter(item, gl.LINK_STATUS))) return null;
  const [mist, glow, layer] = programs;
  const uniform = (item, name) => gl.getUniformLocation(item, name);

  function texture(slot, width, height, format, data, wrap, filter) {
    const item = gl.createTexture();
    gl.activeTexture(gl.TEXTURE0 + slot);
    gl.bindTexture(gl.TEXTURE_2D, item);
    gl.texImage2D(gl.TEXTURE_2D, 0, format, width, height, 0, format, gl.UNSIGNED_BYTE, data);
    for (const key of [gl.TEXTURE_WRAP_S, gl.TEXTURE_WRAP_T]) gl.texParameteri(gl.TEXTURE_2D, key, wrap);
    for (const key of [gl.TEXTURE_MIN_FILTER, gl.TEXTURE_MAG_FILTER]) gl.texParameteri(gl.TEXTURE_2D, key, filter);
    return item;
  }
  const { limit, bytes } = noiseTile();
  const maps = depthMaps();
  texture(0, 256, 256, gl.LUMINANCE, bytes, gl.REPEAT, gl.LINEAR);
  texture(1, WIDTH, HEIGHT, gl.RGBA, maps.depth, gl.CLAMP_TO_EDGE, gl.NEAREST);
  texture(2, WIDTH, HEIGHT, gl.RGBA, maps.tint, gl.CLAMP_TO_EDGE, gl.NEAREST);
  // Only this translucent layer runs at low resolution, the card stretches it smoothly.
  const target = gl.createFramebuffer();
  const surface = texture(3, WIDTH, HEIGHT, gl.RGBA, null, gl.CLAMP_TO_EDGE, gl.LINEAR);
  gl.bindFramebuffer(gl.FRAMEBUFFER, target);
  gl.framebufferTexture2D(gl.FRAMEBUFFER, gl.COLOR_ATTACHMENT0, gl.TEXTURE_2D, surface, 0);
  if (gl.checkFramebufferStatus(gl.FRAMEBUFFER) !== gl.FRAMEBUFFER_COMPLETE) return null;

  // Rectangles: corner, box (centre and half size), gain (lamp factor, constant, lamp phase).
  const corners = [[-1, -1], [1, -1], [-1, 1], [-1, 1], [1, -1], [1, 1]];
  const quad = (box, gain) => corners.flatMap((corner) => [...corner, ...box, ...gain]);
  const phaseOf = (x) => x % (2 * Math.PI);
  const data = [
    ...quad([200 * UNIT + WIDTH * UNIT, HEIGHT * UNIT, WIDTH * UNIT, HEIGHT * UNIT], [0, 0, 0]),
    ...LAMPS.flatMap(([x, y, s]) => [
      ...quad([x, y, 124 * s, 76 * s], [.6, .23, phaseOf(x)]),
      ...quad([x, y, 200 * s, 3 * s], [.42, 0, phaseOf(x)]),
      ...quad([x - 22, 660, 82 * s, 120 * s], [.31, 0, phaseOf(x)]),
    ]),
  ];
  gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
  gl.bufferData(gl.ARRAY_BUFFER, new Float32Array(data), gl.STATIC_DRAW);
  [[2, 0], [4, 8], [3, 24]].forEach(([count, offset], i) => {
    gl.enableVertexAttribArray(i);
    gl.vertexAttribPointer(i, count, gl.FLOAT, false, 36, offset);
  });
  gl.useProgram(mist);
  ['tile', 'depth', 'tint'].forEach((name, i) => gl.uniform1i(uniform(mist, name), i));
  gl.uniform1f(uniform(mist, 'limit'), limit);
  gl.useProgram(layer);
  gl.uniform1i(uniform(layer, 'mist'), 3);
  const at = {
    turn: uniform(mist, 'turn'), sway: uniform(mist, 'sway'), angle: uniform(glow, 'angle'),
    glowView: uniform(glow, 'view'), glowSize: uniform(glow, 'size'), layerView: uniform(layer, 'view'), layerSize: uniform(layer, 'size'),
  };

  return {
    // phase: 0..1 of the whole cycle. x, y, scale: place of the photograph on the canvas.
    draw(phase, x, y, scale) {
      const { width, height } = canvas;
      const angle = phase * 2 * Math.PI;
      // A phone shows a part of the scene: compute only the columns in sight.
      const from = Math.min(WIDTH, Math.max(0, Math.floor((-x / scale / UNIT - 200) / 2) - 1));
      const to = Math.min(WIDTH, Math.max(from, Math.ceil(((width - x) / scale / UNIT - 200) / 2) + 1));
      gl.bindFramebuffer(gl.FRAMEBUFFER, target);
      gl.viewport(0, 0, WIDTH, HEIGHT);
      gl.enable(gl.SCISSOR_TEST);
      gl.scissor(from, 0, to - from, HEIGHT);
      gl.disable(gl.BLEND);
      gl.useProgram(mist);
      gl.uniform1f(at.turn, phase * 256);
      gl.uniform3f(at.sway, 6 * Math.sin(2 * angle), 8 * Math.cos(3 * angle), 0);
      gl.drawArrays(gl.TRIANGLES, 0, 6);

      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
      gl.disable(gl.SCISSOR_TEST);
      gl.viewport(0, 0, width, height);
      gl.clearColor(0, 0, 0, 0);
      gl.clear(gl.COLOR_BUFFER_BIT);
      gl.enable(gl.BLEND);
      gl.blendFunc(gl.ONE, gl.ONE);
      gl.useProgram(glow);
      gl.uniform3f(at.glowView, x, y, scale);
      gl.uniform2f(at.glowSize, width, height);
      gl.uniform1f(at.angle, 2 * angle);
      gl.drawArrays(gl.TRIANGLES, 6, LAMPS.length * 18);
      gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA);
      gl.useProgram(layer);
      gl.uniform3f(at.layerView, x, y, scale);
      gl.uniform2f(at.layerSize, width, height);
      gl.drawArrays(gl.TRIANGLES, 0, 6);
    },
    clear() {
      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
      gl.clearColor(0, 0, 0, 0);
      gl.clear(gl.COLOR_BUFFER_BIT);
    },
  };
}
