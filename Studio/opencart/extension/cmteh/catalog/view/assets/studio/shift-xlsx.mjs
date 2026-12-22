// A one-sheet XLSX without compression. Articles stay text, so Excel keeps leading zeros.
const encoder = new TextEncoder();
const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const LINKS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const PACK = 'http://schemas.openxmlformats.org/package/2006';
const APP = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
const escape = (value) => String(value).replace(/[\x00-\x08\x0b\x0c\x0e-\x1f]/g, '').replace(/[&<>"]/g, (sign) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[sign]);

function crc32(bytes) {
  let crc = -1;
  for (const byte of bytes) {
    crc ^= byte;
    for (let bit = 0; bit < 8; bit++) crc = (crc >>> 1) ^ (0xedb88320 & -(crc & 1));
  }
  return (crc ^ -1) >>> 0;
}

function zip(files) {
  const parts = [], index = [];
  let offset = 0;
  for (const [path, content] of files) {
    const name = encoder.encode(path), data = encoder.encode(content);
    const common = new DataView(new ArrayBuffer(26));
    common.setUint16(0, 20, true); common.setUint16(2, 0x800, true); common.setUint16(8, 0x21, true);
    common.setUint32(10, crc32(data), true); common.setUint32(14, data.length, true); common.setUint32(18, data.length, true);
    common.setUint16(22, name.length, true);
    const tail = new DataView(new ArrayBuffer(14));
    tail.setUint32(10, offset, true);
    parts.push(Uint8Array.of(0x50, 0x4b, 3, 4), common, name, data);
    index.push(Uint8Array.of(0x50, 0x4b, 1, 2, 20, 0), common, tail, name);
    offset += 30 + name.length + data.length;
  }
  const size = index.reduce((sum, part) => sum + part.byteLength, 0);
  const end = new DataView(new ArrayBuffer(22));
  end.setUint32(0, 0x06054b50, true); end.setUint16(8, files.length, true); end.setUint16(10, files.length, true);
  end.setUint32(12, size, true); end.setUint32(16, offset, true);
  return new Blob([...parts, ...index, end], { type: APP + '.sheet' });
}

export function makeXlsx(rows, widths) {
  const head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
  const cell = (value, row, column) => {
    const place = String.fromCharCode(65 + column) + (row + 1);
    return typeof value === 'number' ? `<c r="${place}"><v>${value}</v></c>` : `<c r="${place}" t="inlineStr"><is><t xml:space="preserve">${escape(value)}</t></is></c>`;
  };
  return zip([
    ['[Content_Types].xml', `${head}<Types xmlns="${PACK}/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="${APP}.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="${APP}.worksheet+xml"/></Types>`],
    ['_rels/.rels', `${head}<Relationships xmlns="${PACK}/relationships"><Relationship Id="rId1" Type="${LINKS}/officeDocument" Target="xl/workbook.xml"/></Relationships>`],
    ['xl/workbook.xml', `${head}<workbook xmlns="${MAIN}" xmlns:r="${LINKS}"><sheets><sheet name="Список" sheetId="1" r:id="rId1"/></sheets></workbook>`],
    ['xl/_rels/workbook.xml.rels', `${head}<Relationships xmlns="${PACK}/relationships"><Relationship Id="rId1" Type="${LINKS}/worksheet" Target="worksheets/sheet1.xml"/></Relationships>`],
    ['xl/worksheets/sheet1.xml', `${head}<worksheet xmlns="${MAIN}"><cols>${widths.map((width, i) => `<col min="${i + 1}" max="${i + 1}" width="${width}" customWidth="1"/>`).join('')}</cols><sheetData>${rows.map((row, r) => `<row r="${r + 1}">${row.map((value, c) => cell(value, r, c)).join('')}</row>`).join('')}</sheetData></worksheet>`],
  ]);
}
