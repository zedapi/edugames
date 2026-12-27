export const FRAME_CODE_BYTES = 15;
export const FRAME_CODE_CELL = 16;
export const FRAME_CODE_TOP = 1064;
export const SCENE_CODES = Object.freeze({ idle: 0, match: 1, result: 2, break: 3, end: 4 });

export function crc16(bytes) {
    let crc = 0xffff;
    for (const byte of bytes) {
        crc ^= byte << 8;
        for (let bit = 0; bit < 8; bit += 1) {
            crc = (crc & 0x8000 ? (crc << 1) ^ 0x1021 : crc << 1) & 0xffff;
        }
    }
    return crc;
}

export function encodeFrameCode({ generation, tick, scene, revision }) {
    const bytes = new Uint8Array(FRAME_CODE_BYTES);
    const view = new DataView(bytes.buffer);
    view.setUint16(0, 0xed6a);
    view.setUint16(2, generation);
    view.setUint32(4, tick);
    view.setUint8(8, scene);
    view.setUint16(9, revision % 0x10000);
    view.setUint16(11, crc16(bytes.subarray(0, 11)));
    view.setUint16(13, 0xaaaa);
    return bytes;
}

export function drawFrameCode(context, bytes) {
    for (let cell = 0; cell < bytes.length * 8; cell += 1) {
        const bit = (bytes[cell >> 3] >> (7 - (cell & 7))) & 1;
        context.fillStyle = bit ? '#ffffff' : '#000000';
        context.fillRect(cell * FRAME_CODE_CELL, 0, FRAME_CODE_CELL, FRAME_CODE_CELL);
    }
}
