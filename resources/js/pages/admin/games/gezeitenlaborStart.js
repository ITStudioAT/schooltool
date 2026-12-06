const palette = ['A', 'C', 'V', 'S']
const firstColumn = [0, 0, 1, 2, 3, 4]

// The lowest pair in every template shares the color used for the opening shot.
const layouts = [
    'VAVVSAASCSVV ACSCSASVVCS ACASCASAV SCVCVCC ASSCV AA',
    'SCASSSSASVSC VVAVCVCASVV SCAVAAVCV CCSCVAS SACAC AA',
    'ASSAAASSVVCC VVCSACASVAC SVCSCSCAS AVVSCVC SCVVA AA',
    'SSACCVVSASAC SVVVSVCCAAC CCAVAAACS CSSVVVS CSVAS AA',
    'AASSVVASSSVC VVCCVSVCACC SCVACSSCS AVAVCSC ASVAA AA',
    'CCCSSAVACCSA CVVSASACCVC SVAASAVVV SVSVSCS CASAV AA',
    'CAASACCVCCVV ASCASVSCSVS VSVVSAAAV SAVACSS CVSCC AA',
    'CSACSCCVSCVS SVVCSAVCSSV VACSVSCAV CAVCVAA ASAAS AA',
    'SCCSASVAACCC SAVCASVVAVS SCVVVACSV ASAACVC SSVSC AA',
    'VVSSSCCAVCAA AVASCAVACVA SSCVAVVSS VCSCSAS CCVCS AA',
    'SSVCCSAAAVSA SAVCCSSASCV CCSAAASCC CVVSCVV VASVV AA',
    'ASSAAVACCSVV CAVSVSCCSSV CCVCCSVAC AASVSCV VSAAS AA',
    'SSASAVCSSCVA CAVVSVSSCVV ASACSCCVC ASCVVSA CAVCA AA',
    'VSSCVSVVVCCC CVAVSAAASCA VASCVSACS VSCVCCA AASSS AA',
    'ASVACVVSSSVC VCCSCVAACVC CSCAASACS SAVVCVS VSSAA AA',
    'VSVCSSVAACCC SVSCACCAVVV ACVAVCSCS CVASAAS SVSSA AA',
    'SAVVAAVSCVVC ASVSCAVSCVC AVCSVVAAC SCCSASA SCSCS AA',
    'SSAAVCCVSVAS ASCVCCAVAVA CCVASAVCC SSVSVCS SVSCA AA',
    'SVAVSASCCVSS VAACVVVCCAV VCCCSAAAS VSASCCS SSCVA AA',
    'AAVVACCCSCSS SSVSVVSSAAV CVSVACSCA SACVAVV CCASC AA',
    'SCAVSSAVSCSS CAVSVVVCAAC CCASACCVS SAVCVVS SVAAC AA',
    'SCSSSCSSVSAC CVVAACCCVAC VVASSAVAS ASCVVAA VCCSV AA',
    'SAVCVAVCSSSA SSVCSAVCAAS SACCVCAVA VSAVVCC SSVCC AA',
    'AAASSVACSCSV SCSVVVASACV SCSAASCAC CVVSSCV CAVVC AA',
]

export function randomStart(previousIndex = -1) {
    const choices = layouts.length - (previousIndex < 0 ? 0 : 1)
    const draw = Math.floor(Math.random() * choices)
    const index = previousIndex >= 0 && draw >= previousIndex ? draw + 1 : draw

    const shuffledColors = [...palette]
    for (let position = shuffledColors.length - 1; position > 0; position--) {
        const other = Math.floor(Math.random() * (position + 1))
        const color = shuffledColors[position]
        shuffledColors[position] = shuffledColors[other]
        shuffledColors[other] = color
    }

    const mapping = Object.fromEntries(palette.map((color, position) => [color, shuffledColors[position]]))
    const rows = layouts[index].split(' ').map((row, position) =>
        '.'.repeat(firstColumn[position]) + row.replace(/[ACVS]/g, color => mapping[color])
    )

    return { index, rows, firstShotColor: mapping.A }
}
