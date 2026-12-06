const textEncoder = new TextEncoder()
const crcTable = Uint32Array.from({ length: 256 }, (_, byte) => {
    let crc = byte
    for (let bit = 0; bit < 8; bit++) {
        crc = (crc >>> 1) ^ ((crc & 1) ? 0xedb88320 : 0)
    }
    return crc
})

function checksum(bytes) {
    let crc = 0xffffffff
    for (const byte of bytes) {
        crc = (crc >>> 8) ^ crcTable[(crc ^ byte) & 255]
    }
    return (crc ^ 0xffffffff) >>> 0
}

// The test batch is bounded well below ZIP64 limits. Store each file with its UTF-8 path and CRC32.
export function testZip(entries) {
    const records = []
    const central = []
    let offset = 0
    let centralSize = 0

    for (const { path, bytes } of entries) {
        const name = textEncoder.encode(path)
        const crc = checksum(bytes)
        const local = new DataView(new ArrayBuffer(30))
        local.setUint32(0, 0x04034b50, true)
        local.setUint16(4, 20, true)
        local.setUint16(6, 0x0800, true)
        local.setUint16(12, 0x0021, true)
        local.setUint32(14, crc, true)
        local.setUint32(18, bytes.length, true)
        local.setUint32(22, bytes.length, true)
        local.setUint16(26, name.length, true)
        records.push(local.buffer, name, bytes)

        const directory = new DataView(new ArrayBuffer(46))
        directory.setUint32(0, 0x02014b50, true)
        directory.setUint16(4, 20, true)
        directory.setUint16(6, 20, true)
        directory.setUint16(8, 0x0800, true)
        directory.setUint16(14, 0x0021, true)
        directory.setUint32(16, crc, true)
        directory.setUint32(20, bytes.length, true)
        directory.setUint32(24, bytes.length, true)
        directory.setUint16(28, name.length, true)
        directory.setUint32(42, offset, true)
        central.push(directory.buffer, name)
        centralSize += directory.byteLength + name.length
        offset += local.byteLength + name.length + bytes.length
    }

    const end = new DataView(new ArrayBuffer(22))
    end.setUint32(0, 0x06054b50, true)
    end.setUint16(8, entries.length, true)
    end.setUint16(10, entries.length, true)
    end.setUint32(12, centralSize, true)
    end.setUint32(16, offset, true)

    return new Blob([...records, ...central, end.buffer], { type: 'application/zip' })
}
