import { defineAsyncComponent } from 'vue'
import { numberSystemNotation } from './numberSystemNotation'

const explanationComponents = {
    'binary-to-hexadecimal': defineAsyncComponent(() => import('@/pages/admin/teachingTools/BinaryToHexadecimalExplanation.vue')),
    'hexadecimal-to-binary': defineAsyncComponent(() => import('@/pages/admin/teachingTools/HexadecimalToBinaryExplanation.vue')),
    'decimal-to-hexadecimal': defineAsyncComponent(() => import('@/pages/admin/teachingTools/DecimalToHexadecimalExplanation.vue')),
    'decimal-to-binary': defineAsyncComponent(() => import('@/pages/admin/teachingTools/DecimalToBinaryExplanation.vue')),
    'binary-to-decimal': defineAsyncComponent(() => import('@/pages/admin/teachingTools/BinaryToDecimalExplanation.vue')),
    'hexadecimal-to-decimal': defineAsyncComponent(() => import('@/pages/admin/teachingTools/HexadecimalToDecimalExplanation.vue')),
    'network-fundamentals': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworkFundamentalsExplanation.vue')),
    'network-media': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworkMediaExplanation.vue')),
    'network-communication': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworkCommunicationExplanation.vue')),
    'network-addressing': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworkAddressingExplanation.vue')),
    'network-protocols': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworkProtocolsExplanation.vue')),
    'network-security': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworkSecurityExplanation.vue')),
    'network-operations': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworkOperationsExplanation.vue')),
    'neural-network-learning': defineAsyncComponent(() => import('@/pages/admin/teachingTools/NeuralNetworkExplanation.vue')),
    'database-fundamentals': defineAsyncComponent(() => import('@/pages/admin/teachingTools/DatabaseLearningLab.vue')),
    'table-design': defineAsyncComponent(() => import('@/pages/admin/teachingTools/TableDesignExplanation.vue')),
    'book-queries': defineAsyncComponent(() => import('@/pages/admin/teachingTools/BookQueriesExplanation.vue')),
    'database-workshop': defineAsyncComponent(() => import('@/pages/admin/teachingTools/DatabaseWorkshop.vue')),
    'raspberry-pi': defineAsyncComponent(() => import('@/pages/admin/teachingTools/RaspberryPiLearningLab.vue')),
    'projekt-blink': defineAsyncComponent(() => import('@/pages/admin/teachingTools/RaspberryPiBlinkExplanation.vue')),
    'button-led': defineAsyncComponent(() => import('@/pages/admin/teachingTools/RaspberryPiButtonLedExplanation.vue')),
    'button-led-2': defineAsyncComponent(() => import('@/pages/admin/teachingTools/RaspberryPiButtonLedToggleExplanation.vue')),
}

export const teachingExplanationCategories = [
    { key: 'number-systems', title: 'Zahlensysteme', icon: 'mdi-numeric-2-box-multiple-outline' },
    { key: 'networks', title: 'Netzwerke', icon: 'mdi-lan', previewIcon: 'mdi-lan-connect' },
    { key: 'artificial-intelligence', title: 'Künstliche Intelligenz', icon: 'mdi-brain', previewIcon: 'mdi-brain' },
    {
        key: 'databases', title: 'Datenbanken', icon: 'mdi-database-outline', previewIcon: 'mdi-table',
        overviewRoute: 'teaching-explanations-databases-overview',
    },
    {
        key: 'raspberry-pi', title: 'Raspberry Pi', icon: 'mdi-raspberry-pi',
        overviewRoute: 'teaching-explanations-raspberry-pi-overview',
    },
]

export const teachingExplanations = [
    { key: 'decimal-to-binary', category: 'number-systems', title: 'Dezimal auf Dual', system: 'Dual', base: 2, example: 13, result: '1101', description: 'Immer durch zwei teilen, Reste sammeln und von unten nach oben lesen. Entdecke, wie daraus eine Dualzahl wird.' },
    { key: 'decimal-to-hexadecimal', category: 'number-systems', title: 'Dezimal auf Hexadezimal', system: 'Hexadezimal', base: 16, example: 254, result: 'FE', description: 'Immer durch sechzehn teilen, Reste sammeln und A bis F kennenlernen. Von unten nach oben entsteht die Hexadezimalzahl.' },
    { key: 'binary-to-decimal', category: 'number-systems', title: 'Dual auf Dezimal', sourceBase: 2, sourceSystem: 'Dual', system: 'Dezimal', base: 10, example: '1101', result: '13', description: 'Entdecke die Stellenwerte der Dualzahl und addiere die Werte mit einer 1.' },
    { key: 'hexadecimal-to-decimal', category: 'number-systems', title: 'Hexadezimal auf Dezimal', sourceBase: 16, sourceSystem: 'Hexadezimal', system: 'Dezimal', base: 10, example: 'FE', result: '254', description: 'Lerne die Stellenwerte und die Ziffern A bis F kennen und rechne die Hexadezimalzahl Schritt für Schritt um.' },
    { key: 'binary-to-hexadecimal', category: 'number-systems', title: 'Dual auf Hexadezimal', sourceBase: 2, sourceSystem: 'Dual', system: 'Hexadezimal', base: 16, example: '110101', result: '35', description: 'Bits von rechts in Vierergruppen einteilen, links mit Nullen ergänzen und jede Gruppe in eine Hexziffer umwandeln.' },
    { key: 'hexadecimal-to-binary', category: 'number-systems', title: 'Hexadezimal auf Dual', sourceBase: 16, sourceSystem: 'Hexadezimal', system: 'Dual', base: 2, example: 'AF', result: '10101111', description: 'Jede Hexziffer in genau vier Bits übersetzen und die Vierergruppen von links nach rechts zusammensetzen.' },
    { key: 'network-fundamentals', category: 'networks', title: 'Netzwerkgrundlagen und Geräte', description: 'Entdecke, wie Geräte verbunden sind, Daten austauschen und welche Aufgaben die Netzwerkgeräte übernehmen.' },
    { key: 'network-media', category: 'networks', title: 'Übertragungsmedien, LAN und WLAN', description: 'Entdecke, wie Daten über Kabel, Glasfaser und Funk übertragen werden und wie LAN und WLAN zusammenarbeiten.' },
    { key: 'network-communication', category: 'networks', title: 'Datenkommunikation und Internet', description: 'Entdecke, wie Daten zwischen Geräten und über das Internet ausgetauscht werden.' },
    { key: 'network-addressing', category: 'networks', title: 'IP-Adressen, Netze und Routing', description: 'Begleite ein Paket vom ersten DHCP-Austausch bis zur Antwort. Probiere Netzmasken, Präfixe, Subnetze, Routing, NAT und VLANs aus.' },
    { key: 'network-protocols', category: 'networks', title: 'Netzwerkprotokolle und Dienste', description: 'Entdecke, wie Protokolle und Dienste zusammenarbeiten. Vergleiche Ports, DNS und DHCP, Web und E-Mail, Dateiübertragung und Zugriffsrechte.' },
    { key: 'network-security', category: 'networks', title: 'Netzwerksicherheit und Datenschutz', description: 'Entdecke, wie Schutzziele, MFA, Firewall und Verschlüsselung zusammenwirken. Erkenne typische Angriffe und gehe im Schulnetz sorgsam mit Daten um.' },
    { key: 'network-operations', category: 'networks', title: 'Netzwerke planen, betreiben und Störungen erkennen', description: 'Vergleiche Netzwerktopologien, plane Verbindungen im Gebäude und grenze Störungen ein. Lerne Leistungsbegriffe und Diagnosewerkzeuge mit ihren Grenzen kennen.' },
    { key: 'neural-network-learning', category: 'artificial-intelligence', title: 'Wie ein neuronales Netz lernt', description: 'Verfolge, wie ein neuronales Netz ein Beispiel verarbeitet, seine Ausgabe vergleicht und seine Verbindungen anpasst.' },
    { key: 'table-design', category: 'databases', title: 'Tabellenentwurf', description: 'Plane Spalten, Datentypen und Schlüssel am Beispiel einer Bibliothek.' },
    {
        key: 'book-queries', category: 'databases', title: 'Abfragen',
        description: 'Öffne die Tabelle buch und bearbeite ihre Beispieldatensätze.',
        previewProps: { openImmediately: true },
    },
    {
        key: 'raspberry-pi', category: 'raspberry-pi', title: 'Erste Schritte',
        description: 'Lerne den Raspberry Pi Pico 2 kennen und starte mit MicroPython.',
    },
    {
        key: 'projekt-blink', category: 'raspberry-pi', title: 'Projekt Blink',
        description: 'Wir lassen eine externe LED blinken.',
        inline: true,
    },
    {
        key: 'button-led', category: 'raspberry-pi', title: 'Button & LED - Teil 1',
        description: 'Mit einem Drucktaster schaltest du eine LED an und aus.',
        inline: true,
    },
    {
        key: 'button-led-2', category: 'raspberry-pi', title: 'Button & LED - Teil 2',
        description: 'Baue eine Mini-Tischlampe: Ein Tastendruck schaltet die LED ein, der nächste schaltet sie aus.',
        inline: true,
    },
].map(item => item.category === 'number-systems'
    ? { sourceSystem: 'Dezimal', ...item, ...numberSystemNotation(item.base), sourceNotation: numberSystemNotation(item.sourceBase || 10) }
    : item)

export function teachingExplanationComponent(key) {
    return explanationComponents[key] || null
}
