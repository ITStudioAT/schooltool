<template>
    <article
        class="blink-explanation"
        :class="{ 'blink-explanation--embedded': embedded }"
        :aria-labelledby="embedded ? undefined : 'raspberry-pi-blink-title'"
    >
        <div class="blink-topbar">
            <header v-if="!embedded" class="blink-header">
                <h1 id="raspberry-pi-blink-title">Projekt Blink</h1>
            </header>
            <a
                class="blink-pdf-download"
                :href="projektBlinkPdf"
                download="projekt-blink.pdf"
                target="_blank"
                rel="noopener"
            >Projekt Blink als PDF</a>
        </div>

        <nav class="blink-page-nav" aria-label="Projekt-Blink-Seiten">
            <button
                v-for="page in pages"
                :key="page.number"
                type="button"
                class="blink-page-button"
                :aria-label="`Seite ${page.number}: ${page.title}`"
                :aria-current="currentPage === page.number ? 'step' : undefined"
                @click="goToPage(page.number)"
            >
                <span class="blink-page-number" aria-hidden="true">{{ page.number }}</span>
                {{ page.title }}
            </button>
        </nav>

        <section v-if="currentPage === 1" class="blink-section blink-goal" aria-labelledby="blink-goal-title">
            <div class="blink-goal-stage">
                <div class="blink-goal-copy">
                    <h2 id="blink-goal-title" ref="sectionHeading" tabindex="-1">Ziel</h2>
                    <p class="blink-lead">Wir lassen eine <strong>externe LED blinken.</strong></p>
                    <p class="blink-intro">
                        Diesmal sitzt die LED nicht auf der Platine, sondern wird von dir über einen GPIO-Anschluss mit dem
                        Raspberry Pi Pico 2 verbunden.
                    </p>
                </div>
                <svg
                    class="blink-goal-display"
                    viewBox="0 0 440 250"
                    aria-hidden="true"
                    focusable="false"
                >
                    <path d="M22 40H418M22 78H418M22 116H418M22 154H418M22 192H418M22 230H418M44 21V231M88 21V231M132 21V231M176 21V231M220 21V231M264 21V231M308 21V231M352 21V231M396 21V231" fill="none" stroke="var(--muted)" opacity=".45" />
                    <path d="M44 168H96V110H126M320 168H354V110H396" fill="none" stroke="var(--active)" stroke-width="3" opacity=".85" />
                    <path d="M208 155V220M232 155V202" fill="none" stroke="var(--line)" stroke-width="5" stroke-linecap="round" />
                    <path d="M193 149V111a27 27 0 0 1 54 0v38Z" fill="#d32f2f" stroke="#fbe8e8" stroke-width="3" />
                    <path d="M190 149H250V157H190Z" fill="#fbe8e8" />
                    <path d="M201 115q0-15 12-21m7-27V50m-41 26-10-12m92 12 10-12m-117 51h14m104 0h14" fill="none" stroke="#fbe8e8" stroke-width="3" stroke-linecap="round" />
                    <text x="44" y="214" fill="var(--active)" font-family="var(--mono)" font-size="17">GPIO</text>
                    <text x="396" y="214" fill="var(--active)" font-family="var(--mono)" font-size="17" text-anchor="end">LED</text>
                </svg>
            </div>
            <p class="blink-goal-definition">
                <strong>GPIO</strong> steht für <strong>General-Purpose Input/Output</strong>, also
                <strong>frei nutzbarer Ein- und Ausgang</strong>. Als Eingang kann der Anschluss zum Beispiel einen
                Taster abfragen. Hier nutzen wir ihn als Ausgang: Der Pico 2 schaltet damit die LED ein und aus.
            </p>
        </section>

        <section v-else-if="currentPage === 2" class="blink-section" aria-labelledby="blink-parts-title">
            <h2 id="blink-parts-title" ref="sectionHeading" tabindex="-1">Das brauchst du</h2>
            <ul class="parts-list">
                <li><strong>1 Raspberry Pi Pico 2 mit angelöteten Stiftleisten</strong></li>
                <li><strong>1 Micro-USB-Datenkabel</strong> (es muss Daten übertragen können, nicht nur laden)</li>
                <li><strong>1 Breadboard (Steckbrett)</strong> mit mindestens 26 nummerierten Spalten, z. B. 30</li>
                <li><strong>1 LED</strong></li>
                <li><strong>1 Widerstand 220 Ω</strong></li>
                <li><strong>1 Jumperkabel</strong> mit zwei Steckern für die Verbindung zu GND</li>
            </ul>
        </section>

        <section
            v-else-if="currentPage === 3 || currentPage === 4"
            class="blink-section"
            :aria-labelledby="currentPage === 3 ? 'blink-resistors-title' : 'blink-color-code-title'"
        >
            <h2
                :id="currentPage === 3 ? 'blink-resistors-title' : 'blink-color-code-title'"
                ref="sectionHeading"
                tabindex="-1"
            >{{ currentPage === 3 ? 'Widerstände' : 'Farbcode' }}</h2>

            <template v-if="currentPage === 4">
                <p class="resistor-lead">
                    Der <strong>4-Band-Code</strong> verrät dir mit vier Farbringen, wie viel Ohm (Ω) ein Widerstand hat.
                    Lies von links nach rechts. Bei unseren Beispielen ist der goldene Ring rechts.
                </p>
                <h3 class="section-subheading">Unser Beispiel: Rot – Rot – Braun – Gold</h3>
                <ol class="lookup-steps">
                    <li><strong>Rot:</strong> Die erste Ziffer ist 2.</li>
                    <li><strong>Rot:</strong> Die zweite Ziffer ist 2. Zusammen ergibt das <strong>22</strong>.</li>
                    <li><strong>Braun:</strong> Rechne die Zahl <strong>mal 10</strong>.</li>
                    <li><strong>Gold:</strong> Der Wert darf um <strong>5 % nach oben oder unten</strong> abweichen.</li>
                </ol>
                <div class="calc-box">
                    <p class="calc-formula">22 × 10 = 220 Ω</p>
                    <p class="calc-note">Die erlaubte Abweichung heißt Toleranz. Hier sind 209 bis 231 Ω möglich.</p>
                </div>
            </template>

            <p v-if="currentPage === 3" class="resistor-intro">
                Für Projekt Blink brauchst du den <strong>220-Ω-Widerstand</strong>. Die beiden anderen Werte stehen nur zum
                Vergleichen. Wie du die Farbringe liest und nachschlägst, zeigt Seite 4 (<strong>Farbcode</strong>).
            </p>
            <h3 v-if="currentPage === 4" class="section-subheading">Schau dir die Farbringe an</h3>
            <ul class="resistor-list" aria-label="Widerstände mit ihren vier Farbringen">
                <li
                    v-for="resistor in resistors"
                    :key="resistor.value"
                    class="resistor-row"
                    :class="{ 'resistor-row--project': resistor.forProject }"
                >
                    <svg
                        class="resistor-drawing"
                        viewBox="0 0 220 64"
                        aria-hidden="true"
                        focusable="false"
                    >
                        <line x1="4" y1="32" x2="216" y2="32" stroke="#647785" stroke-width="5" stroke-linecap="round" />
                        <rect x="46" y="14" width="128" height="36" rx="14" fill="#efe3c2" stroke="#8d7b52" stroke-width="1.5" />
                        <rect
                            v-for="(band, bandIndex) in resistor.bands"
                            :key="bandIndex"
                            :x="bandPositions[bandIndex]"
                            y="14"
                            :width="bandIndex === 3 ? 12 : 11"
                            height="36"
                            :fill="bandHexColors[band]"
                            stroke="rgba(25, 50, 71, 0.28)"
                            stroke-width="1"
                        />
                    </svg>
                    <div class="resistor-details">
                        <p class="resistor-meta">
                            <strong class="resistor-value">{{ resistor.value }}</strong>
                            <span v-if="resistor.forProject" class="resistor-tag resistor-tag--project">
                                Für Projekt Blink
                            </span>
                            <span v-else class="resistor-tag">Nur zum Vergleichen</span>
                        </p>
                        <p class="resistor-colors">
                            <span class="resistor-colors-label">Farbringe:</span> {{ resistor.bands.join(', ') }}
                        </p>
                    </div>
                </li>
            </ul>

            <details v-if="currentPage === 4" class="blink-reference">
                <summary id="blink-color-table-heading">Farbtabelle zum Nachschlagen</summary>
                <p class="color-table-note">
                    Suche die Farbe in der linken Spalte. Die Nummer des Rings sagt dir, welche Spalte du brauchst.
                    Braun bedeutet zum Beispiel am ersten Ring <strong>1</strong>, am dritten Ring <strong>×10</strong>.
                </p>
                <div class="color-table-wrap">
                    <table class="color-table" aria-labelledby="blink-color-table-heading">
                        <thead>
                            <tr>
                                <th scope="col">Farbe</th>
                                <th scope="col">Ziffer (Ring 1 &amp; 2)</th>
                                <th scope="col">Faktor (Ring 3)</th>
                                <th scope="col">Toleranz (Ring 4)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="color in colorReference" :key="color.name">
                                <th scope="row">
                                    <span
                                        class="color-swatch"
                                        :style="{ backgroundColor: bandHexColors[color.name] }"
                                        aria-hidden="true"
                                    ></span>{{ color.name }}
                                </th>
                                <td>{{ color.digit }}</td>
                                <td>{{ color.factor }}</td>
                                <td>{{ color.tolerance }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="color-table-note">Ein Strich bei „Toleranz“ bedeutet: Diese Farbe ist dort nicht üblich.</p>
            </details>
        </section>

        <section v-else-if="currentPage === 5" class="blink-section" aria-labelledby="blink-components-title">
            <h2 id="blink-components-title" ref="sectionHeading" tabindex="-1">LED und Widerstand kurz verstehen</h2>
            <div class="component-grid">
                <div class="component-card">
                    <h3>LED: gepolt (mit Plus und Minus)</h3>
                    <svg class="symbol-drawing" viewBox="0 0 250 116" role="img" aria-label="Schaltzeichen einer LED: Dreieck von der Anode zum Strich der Kathode mit zwei nach außen zeigenden Pfeilen für Licht">
                        <line x1="16" y1="66" x2="84" y2="66" stroke="#193247" stroke-width="3.5" />
                        <polygon points="84,44 84,88 128,66" fill="#ffffff" stroke="#193247" stroke-width="3" stroke-linejoin="round" />
                        <line x1="128" y1="42" x2="128" y2="90" stroke="#193247" stroke-width="4" stroke-linecap="round" />
                        <line x1="128" y1="66" x2="198" y2="66" stroke="#193247" stroke-width="3.5" />
                        <line x1="106" y1="46" x2="126" y2="24" stroke="#006b70" stroke-width="2.5" stroke-linecap="round" />
                        <polyline points="117,25 126,24 125,33" fill="none" stroke="#006b70" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
                        <line x1="120" y1="52" x2="140" y2="30" stroke="#006b70" stroke-width="2.5" stroke-linecap="round" />
                        <polyline points="131,31 140,30 139,39" fill="none" stroke="#006b70" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
                        <text x="16" y="56" font-size="15" font-weight="800" fill="#155654">+</text>
                        <text x="206" y="71" font-size="16" font-weight="800" fill="#193247">−</text>
                        <text x="148" y="24" font-size="12" font-weight="700" fill="#006b70">Licht</text>
                        <text x="16" y="108" font-size="12" font-weight="700" fill="#193247">Anode</text>
                        <text x="152" y="108" font-size="12" font-weight="700" fill="#193247">Kathode</text>
                    </svg>
                    <ul class="fact-list">
                        <li><strong>Anode (+, langes Bein):</strong> kommt über den Widerstand an GP15.</li>
                        <li>
                            <strong>Kathode (−, kurzes Bein):</strong> hat die flache Gehäuseseite (abgeflacht) und kommt an GND.
                            Im Schaltzeichen markiert sie <strong>der Strich</strong> neben dem Dreieck.
                        </li>
                        <li><strong>Zwei Pfeile nach außen:</strong> stehen für das Licht, das die LED abgibt.</li>
                        <li>Die LED ist gepolt: Drehst du sie falsch herum, bleibt sie dunkel.</li>
                    </ul>
                </div>

                <div class="component-card">
                    <h3>Widerstand: keine Richtung</h3>
                    <svg class="symbol-drawing" viewBox="0 0 250 116" role="img" aria-label="Schaltzeichen eines Widerstands als Zickzack mit der Beschriftung 220 Ohm">
                        <line x1="20" y1="66" x2="75" y2="66" stroke="#193247" stroke-width="3.5" />
                        <polyline points="75,66 85,44 105,88 125,44 145,88 165,44 175,66" fill="none" stroke="#193247" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" />
                        <line x1="175" y1="66" x2="230" y2="66" stroke="#193247" stroke-width="3.5" />
                        <text x="125" y="22" text-anchor="middle" font-size="13" font-weight="700" fill="#193247">220 Ω</text>
                        <text x="125" y="108" text-anchor="middle" font-size="12" fill="#4a6374">keine Plus-/Minus-Seite</text>
                    </svg>
                    <ul class="fact-list">
                        <li><strong>Keine Plus-/Minus-Seite:</strong> Die Einbaurichtung ist elektrisch egal – du kannst ihn beliebig drehen.</li>
                        <li><strong>Zickzack im Schaltplan:</strong> Dieses Zickzack ist das Schaltzeichen für den Widerstand (oft auch als Rechteck gezeichnet).</li>
                        <li><strong>In Reihe geschaltet</strong> begrenzt er den Strom durch die LED und schützt so die LED und den Pico-2-Anschluss.</li>
                    </ul>
                </div>
            </div>

        </section>

        <section v-else-if="currentPage === 6" class="blink-section" aria-labelledby="blink-physics-title">
            <h2 id="blink-physics-title" ref="sectionHeading" tabindex="-1">Physik &amp; Berechnung</h2>

            <div class="physics-layout">
                <div>
                    <h3 class="section-subheading">Was habe ich?</h3>
                    <ul class="physics-givens">
                        <li><strong>Spannung am Pico-Ausgang:</strong> U<sub>ges</sub> ≈ 3,3 Volt (V), wenn GP15 eingeschaltet ist.</li>
                        <li><strong>Spannung an der roten LED:</strong> U<sub>LED</sub> ≈ 2,0 V als Rechenwert.</li>
                        <li><strong>Widerstand:</strong> R = 220 Ohm (Ω).</li>
                    </ul>

                    <h3 class="section-subheading">Was brauche ich?</h3>
                    <p class="physics-copy">
                        Wir suchen die <strong>Stromstärke <var>I</var> durch die rote LED</strong>. Sie wird in Ampere (A)
                        oder Milliampere (mA) angegeben. Damit prüfen wir, ob der Widerstand den Strom ausreichend begrenzt.
                        Für die Rechnung brauchen wir zuerst die Spannung am Widerstand.
                    </p>

                    <figure class="physics-diagram">
                        <svg
                            viewBox="0 0 360 152"
                            role="img"
                            aria-labelledby="blink-physics-diagram-title blink-physics-diagram-desc"
                        >
                            <title id="blink-physics-diagram-title">Ein Stromweg durch Widerstand und LED</title>
                            <desc id="blink-physics-diagram-desc">
                                Von GP15 geht die Leitung über den 220-Ohm-Widerstand und die rote LED zu GND.
                                Am Widerstand fallen etwa 1,3 Volt ab, an der LED etwa 2,0 Volt.
                            </desc>
                            <g fill="#193247" font-size="15" font-weight="700" text-anchor="middle">
                                <text x="34" y="23">GP15</text>
                                <text x="117" y="23">220 Ω</text>
                                <text x="227" y="23">Rote LED</text>
                                <text x="326" y="23">GND</text>
                            </g>
                            <g fill="none" stroke="#193247" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M34 65H89 M145 65H207 M235 65H326" />
                                <rect x="89" y="54" width="56" height="22" rx="2" fill="#e0f3f0" />
                                <path d="M207 52V78L235 65Z" fill="#fbe8e8" />
                                <path d="M235 51V79" />
                                <circle cx="34" cy="65" r="4" fill="#193247" />
                                <circle cx="326" cy="65" r="4" fill="#193247" />
                            </g>
                            <g fill="none" stroke="#006b70" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M218 49L229 37 M223 37H229V43 M232 51L243 39 M237 39H243V45" />
                                <path d="M106 119H254 M247 113L254 119L247 125" />
                            </g>
                            <g fill="#155654" font-size="15" font-weight="700" text-anchor="middle">
                                <text x="34" y="99">≈ 3,3 V</text>
                                <text x="117" y="99">≈ 1,3 V</text>
                                <text x="227" y="99">≈ 2,0 V</text>
                                <text x="326" y="99">0 V</text>
                                <text x="180" y="145">Stromrichtung</text>
                            </g>
                        </svg>
                        <figcaption>Ein Stromweg, kein Abzweig: Widerstand und LED liegen in Reihe.</figcaption>
                    </figure>
                </div>

                <div>
                    <h3 class="section-subheading">Wie berechne ich es – und warum?</h3>
                    <ol class="physics-steps">
                        <li>
                            <h4 class="section-subheading">1. Spannung am Widerstand finden</h4>
                            <p class="physics-rule"><strong>Spannungsregel:</strong> U<sub>ges</sub> = U<sub>LED</sub> + U<sub>R</sub></p>
                            <p class="physics-copy">
                                <strong>Warum?</strong> LED und Widerstand teilen sich die Gesamtspannung (Maschenregel).
                                Ziehen wir die LED-Spannung ab, bleibt die Spannung am Widerstand.
                            </p>
                            <p class="physics-equation">U<sub>R</sub> = 3,3 V − 2,0 V = <strong>1,3 V</strong></p>
                        </li>
                        <li>
                            <h4 class="section-subheading">2. Stromstärke berechnen</h4>
                            <p class="physics-rule"><strong>Ohmsches Gesetz:</strong> U<sub>R</sub> = <var>R</var> · <var>I</var></p>
                            <p class="physics-copy">
                                <strong>Warum teilen?</strong> Damit die Stromstärke <var>I</var> allein steht, teilen wir
                                beide Seiten der Gleichung durch den Widerstand <var>R</var>. So erhalten wir
                                <var>I</var> = U<sub>R</sub> ÷ <var>R</var>. Für die Spannung am Widerstand setzen wir
                                die <strong>1,3 V</strong> aus Schritt 1 ein.
                            </p>
                            <p class="physics-equation"><var>I</var> = 1,3 V ÷ 220 Ω ≈ 0,0059 A = <strong>5,9 mA</strong></p>
                            <p class="physics-unit">1 A = 1.000 mA.</p>
                        </li>
                        <li>
                            <h4 class="section-subheading">3. Ergebnis auf die LED übertragen</h4>
                            <p class="physics-rule"><strong>Stromregel der Reihenschaltung:</strong> <var>I</var><sub>R</sub> = <var>I</var><sub>LED</sub></p>
                            <p class="physics-copy">
                                <strong>Warum?</strong> Der Strom hat nur einen Weg: durch den Widerstand und durch die LED.
                                Durch beide fließt daher derselbe Strom.
                            </p>
                        </li>
                    </ol>

                    <div class="calc-box physics-copy">
                        <p>
                            <strong>Ergebnis: ungefähr 6 Milliampere (mA).</strong>
                            Das liegt unter den 10 mA, die in der Beschreibung für die rote LED empfohlen werden.
                        </p>
                    </div>
                </div>
            </div>

            <details class="blink-reference">
                <summary>Woher kommen die Zahlen?</summary>
                <h3 class="section-subheading">Spannung und Strom einer LED: Werte aus der Beschreibung</h3>
                <figure class="led-description">
                    <img
                        :src="ledDescriptionImage"
                        width="496"
                        height="129"
                        alt="Englische Tabelle mit Spannungsbereich, maximalem und empfohlenem Strom je LED-Farbe"
                    >
                    <figcaption>Ausschnitt aus der LED-Beschreibung. Die Werte stehen unten auf Deutsch.</figcaption>
                </figure>
                <p class="example-disclaimer">
                    Ein separates Datenblatt liegt uns nicht vor. Die 2,0 V liegen im angegebenen Bereich für die rote
                    LED. Das ist ein Rechenwert, kein Messwert.
                </p>
                <ul class="value-list" aria-label="Beispielwerte für rote, grüne und blaue LEDs">
                    <li><strong>Rot:</strong> 1,9–2,2 V · max. 20 mA · empfohlen 10 mA</li>
                    <li><strong>Grün:</strong> 2,9–3,4 V · max. 10 mA · empfohlen 5 mA</li>
                    <li><strong>Blau:</strong> 2,9–3,4 V · max. 10 mA · empfohlen 5 mA</li>
                </ul>
                <p class="example-disclaimer">
                    „Max.“ ist die angegebene Obergrenze für diese LED, kein Zielwert. Grün und Blau lassen hier
                    weniger Spannung für den Widerstand übrig. Dann fließt weniger Strom und sie können schwächer leuchten.
                </p>
            </details>
        </section>

        <section v-else-if="currentPage === 7" class="blink-section" aria-labelledby="blink-breadboard-title">
            <h2 id="blink-breadboard-title" ref="sectionHeading" tabindex="-1">Das Breadboard (Steckbrett) verstehen</h2>
            <div class="breadboard-layout">
                <figure class="breadboard-figure">
                    <svg class="breadboard-drawing" viewBox="0 0 320 236" role="img" aria-label="Vereinfachtes Breadboard mit drei nummerierten Spalten, grün verbundenen Fünfergruppen A bis E und F bis J, Mittelgraben in der Mitte und getrennten längs verlaufenden Plus- und Minus-Leisten">
                        <rect x="40" y="8" width="272" height="220" rx="8" fill="#fbfcfd" stroke="#b8c7d1" stroke-width="1.5" />
                        <line x1="64" y1="24" x2="150" y2="24" stroke="#d32f2f" stroke-width="3" stroke-linecap="round" />
                        <line x1="170" y1="24" x2="258" y2="24" stroke="#d32f2f" stroke-width="3" stroke-linecap="round" />
                        <text x="51" y="29" font-size="14" font-weight="800" fill="#d32f2f">+</text>
                        <line x1="64" y1="212" x2="150" y2="212" stroke="#1e63b6" stroke-width="3" stroke-linecap="round" />
                        <line x1="170" y1="212" x2="258" y2="212" stroke="#1e63b6" stroke-width="3" stroke-linecap="round" />
                        <text x="51" y="217" font-size="15" font-weight="800" fill="#1e63b6">−</text>
                        <rect x="40" y="100" width="272" height="22" fill="#e3ebf0" />
                        <line x1="40" y1="100" x2="312" y2="100" stroke="#9fb3c0" stroke-width="1" stroke-dasharray="4 3" />
                        <line x1="40" y1="122" x2="312" y2="122" stroke="#9fb3c0" stroke-width="1" stroke-dasharray="4 3" />
                        <text x="176" y="115" text-anchor="middle" font-size="12" font-weight="700" fill="#36586e">Mittelgraben</text>
                        <g v-for="column in breadboardColumns" :key="column.number">
                            <text :x="column.x" y="45" text-anchor="middle" font-size="12" font-weight="700" fill="#4a6374">{{ column.number }}</text>
                            <line :x1="column.x" y1="54" :x2="column.x" y2="90" stroke="#2e8b57" stroke-width="6" stroke-linecap="round" />
                            <circle v-for="holeY in upperHoleRows" :key="`top-${column.number}-${holeY}`" :cx="column.x" :cy="holeY" r="3" fill="#ffffff" stroke="#193247" stroke-width="1.4" />
                            <line :x1="column.x" y1="132" :x2="column.x" y2="168" stroke="#2e8b57" stroke-width="6" stroke-linecap="round" />
                            <circle v-for="holeY in lowerHoleRows" :key="`bottom-${column.number}-${holeY}`" :cx="column.x" :cy="holeY" r="3" fill="#ffffff" stroke="#193247" stroke-width="1.4" />
                        </g>
                        <text x="84" y="76" text-anchor="middle" font-size="12.5" font-weight="700" fill="#1f6f43">A–E</text>
                        <text x="84" y="154" text-anchor="middle" font-size="12.5" font-weight="700" fill="#1f6f43">F–J</text>
                    </svg>
                    <figcaption class="diagram-legend">
                        Grüne Linien = verbundene 5er-Gruppe · Rote Linie = + Leiste · Blaue Linie = − Leiste · Lücke in der Leiste = mögliche Unterbrechung in der Mitte
                    </figcaption>
                </figure>
                <ul class="fact-list breadboard-facts">
                    <li>
                        <strong>Fünfergruppen je Spalte:</strong> In einer nummerierten Spalte (z. B. Spalte 1) sind auf EINER Seite
                        fünf Kontakte miteinander verbunden: <strong>A–E</strong>. Die Gruppe <strong>F–J</strong> auf der anderen
                        Seite ist eine eigene, getrennte Gruppe.
                    </li>
                    <li><strong>Mittelgraben:</strong> Der Mittelgraben in der Mitte trennt A–E und F–J voneinander.</li>
                    <li>
                        <strong>+/−-Leisten längs:</strong> Die roten (+) und blauen (−) Leisten verbinden <strong>längs</strong> entlang
                        des Bretts. Sie sind <strong>nicht automatisch versorgt</strong> – ohne eigene Stromquelle liegt dort keine
                        Spannung an. Je nach Brett sind sie <strong>in der Mitte unterbrochen</strong>.
                    </li>
                    <li>
                        <strong>Für Projekt Blink:</strong> Der Pico 2 sitzt längs über dem Mittelgraben. Die +/−-Leisten
                        bleiben frei; das Jumperkabel führt zur Kontaktgruppe des GND-Pins.
                    </li>
                    <li>
                        <strong>Wichtig für die LED:</strong> Anode und Kathode der LED müssen in <strong>zwei verschiedenen
                        Kontaktgruppen</strong> stecken – zum Beispiel eine in A–E und die andere in F–J auf der anderen Seite des Mittelgrabens.
                    </li>
                </ul>
            </div>
        </section>

        <section v-else-if="currentPage === 8" class="blink-section blink-wiring" aria-labelledby="blink-wiring-title">
            <h2 id="blink-wiring-title" ref="sectionHeading" tabindex="-1">LED anschließen</h2>

            <div class="usb-warning" role="note" aria-label="Warnhinweis: Bauen nur bei ausgestecktem USB">
                <p class="usb-warning-title">Bauen nur bei ausgestecktem USB</p>
                <p class="usb-warning-text">
                    <strong>Nur ohne Strom verkabeln!</strong> Ziehe das USB-Kabel vor dem Aufbau und vor jeder Änderung an der Schaltung ab. Stecke es erst nach der Kontrolle wieder ein.
                </p>
            </div>

            <BlinkWiringGuide :step="wiringStep" @update:step="goToWiringStep" />

            <details class="blink-reference">
                <summary>Tipps und Kontrolle vor dem Einstecken</summary>
                <div class="wiring-notes">
                    <p>
                        <strong>Widerstand nicht weglassen:</strong> Der 220-Ω-Widerstand liegt in Reihe zur LED und
                        begrenzt den Strom. Ohne ihn können die LED und der GPIO-Anschluss beschädigt werden.
                        Der Widerstand hat keine Polung; die vier Farbringe helfen dir, ihn zu erkennen.
                    </p>
                    <p>
                        <strong>LED richtig herum einsetzen:</strong> Die Kathode ist das kurze Bein an der abgeflachten
                        Gehäuseseite. Anode und Kathode gehören in zwei verschiedene Fünfergruppen.
                    </p>
                    <p>
                        <strong>Im Programm zählt GP15:</strong> „Pin 20“ bezeichnet die Position auf der Platine.
                        Im Code verwendest du die GPIO-Nummer 15, nicht 20.
                    </p>
                </div>
            </details>
        </section>

        <section v-else-if="currentPage === 9" class="blink-section" aria-labelledby="blink-code-title">
            <h2 id="blink-code-title" ref="sectionHeading" tabindex="-1">Blinken programmieren</h2>
            <p>
                Schließe den fertig verkabelten Pico 2 jetzt wieder per Micro-USB-Datenkabel an deinen Computer an und öffne
                <strong>Thonny</strong>. Darunter steht das MicroPython-Programm für GP15.
            </p>

            <div class="code-card">
                <div class="code-toolbar">
                    <span class="code-label">MicroPython-Programm · für Thonny</span>
                </div>
                <pre class="code-example" aria-label="MicroPython-Programm für eine externe LED an GP15"><code>{{ blinkCode }}</code></pre>
            </div>

            <dl class="code-notes">
                <div>
                    <dt><code>from machine import Pin</code> und <code>from time import sleep</code></dt>
                    <dd>
                        Holt zwei Bausteine in dein Programm: <code>Pin</code> zum Steuern eines Anschlusses und
                        <code>sleep</code> für Wartezeiten.
                    </dd>
                </div>
                <div>
                    <dt><code>led = Pin(15, Pin.OUT)</code></dt>
                    <dd>
                        Richtet <strong>GP15</strong> als Ausgang (<code>Pin.OUT</code>) ein. Die Variable <code>led</code>
                        verweist auf das Pin-Objekt. Hier zählt die GPIO-Nummer 15 – nicht Pin 20.
                    </dd>
                </div>
                <div>
                    <dt><code>while True:</code></dt>
                    <dd>
                        Eine Endlosschleife: Alles, was darunter mit vier Leerzeichen eingerückt ist, wiederholt der Pico 2
                        immer und immer wieder, bis du das Programm stoppst.
                    </dd>
                </div>
                <div>
                    <dt><code>led.on()</code> und <code>sleep(0.5)</code></dt>
                    <dd>Schaltet die LED ein und wartet 0,5 Sekunden. Während dieser Pause bleibt die LED an.</dd>
                </div>
                <div>
                    <dt><code>led.off()</code> und <code>sleep(0.5)</code></dt>
                    <dd>
                        Schaltet die LED aus und wartet weitere 0,5 Sekunden. Danach springt das Programm zurück zu
                        <code>led.on()</code>. In Python schreibt man 0,5 Sekunden mit Dezimalpunkt als <code>0.5</code>.
                    </dd>
                </div>
            </dl>

            <div class="thonny-grid">
                <div class="info-card">
                    <h3>In Thonny starten und stoppen</h3>
                    <ol class="card-list">
                        <li>Kopiere den Code und füge ihn oben in den Editor von Thonny ein.</li>
                        <li>
                            Klicke oben auf <strong>„Ausführen“</strong> (grünes Dreieck oder Taste F5). Die externe LED
                            blinkt im Halbsekundentakt: 0,5 Sekunden an, 0,5 Sekunden aus.
                        </li>
                        <li>
                            Zum Beenden klickst du in Thonny auf <strong>„Stoppen“</strong> (rotes Stoppschild, „Stop/Restart“).
                            Erst dann hört die Schleife auf.
                        </li>
                    </ol>
                </div>
                <div class="info-card">
                    <h3>Probier es aus: Dauer ändern</h3>
                    <p>
                        Ändere in beiden Zeilen <code>sleep(0.5)</code> die Zahl zum Beispiel auf <code>0.2</code> für ein
                        schnelleres Blinken oder auf <code>1</code> für eine Sekunde. Klicke danach erneut auf
                        <strong>„Ausführen“</strong> und beobachte den Unterschied.
                    </p>
                    <p class="info-hint">
                        Leuchtet die LED gar nicht? Stoppe das Programm, trenne den Pico 2 vom USB und prüfe Pin 20 (GP15),
                        den Farbcode des 220-Ω-Widerstands und die Richtung der LED.
                    </p>
                </div>
            </div>
        </section>

        <section v-else class="blink-section" aria-labelledby="blink-optimized-code-title">
            <h2 id="blink-optimized-code-title" ref="sectionHeading" tabindex="-1">Code optimieren</h2>
            <p>
                Die LED blinkt genauso wie vorher. Wir machen das Programm leichter lesbar und sorgen dafür,
                dass die LED beim Abbrechen ausgeht.
            </p>

            <div class="code-card">
                <div class="code-toolbar">
                    <span class="code-label">MicroPython · mit Kommentaren und sauberem Abbruch</span>
                </div>
                <pre class="code-example" aria-label="Kommentiertes Blinkprogramm mit Abbruchbehandlung"><code>{{ optimizedBlinkCode }}</code></pre>
            </div>

            <dl class="code-notes">
                <div>
                    <dt><code>try:</code> – Code ausführen</dt>
                    <dd>Python führt die eingerückte Blinkschleife wie gewohnt aus. Wird sie unterbrochen, prüft Python, ob ein passender <code>except</code>-Block da ist.</dd>
                </div>
                <div>
                    <dt><code>except KeyboardInterrupt:</code> – Abbruch abfangen</dt>
                    <dd>Mit <kbd>Strg</kbd>+<kbd>C</kbd> in der Thonny-Kommandozeile unterbrichst du das laufende Programm. Dieser Block fängt nur diesen Abbruch ab und meldet „Blinken beendet.“ Andere Fehler bleiben sichtbar.</dd>
                </div>
                <div>
                    <dt><code>finally:</code> – LED ausschalten</dt>
                    <dd>Sobald Python den <code>try</code>-Block verlässt, schaltet <code>led.off()</code> die LED aus – auch wenn in der Schleife ein anderer Fehler auftritt.</dd>
                </div>
                <div>
                    <dt><code>#</code> – Kommentar schreiben</dt>
                    <dd>Ein <code>#</code> beginnt außerhalb von Anführungszeichen einen Kommentar. Er kann in einer eigenen Zeile oder hinter einer Anweisung stehen. Python ignoriert ihn bis zum Zeilenende. Gute Kommentare erklären zum Beispiel, warum hier GPIO&nbsp;15 und nicht Pin&nbsp;20 im Code steht.</dd>
                </div>
            </dl>
            <p class="code-test-note">
                <strong>Zum Ausprobieren:</strong> Nutze <kbd>Strg</kbd>+<kbd>C</kbd> statt „Stop/Restart“.
                Bei einem Neustart läuft der Abbruchcode nicht unbedingt.
            </p>
        </section>

        <div class="blink-page-actions">
            <button
                type="button"
                class="blink-page-action"
                :disabled="isFirstPage"
                @click="goToPage(currentPage - 1)"
            >Zurück</button>
            <p class="blink-page-status" aria-live="polite">Seite {{ currentPage }} von {{ pageCount }}</p>
            <button
                type="button"
                class="blink-page-action blink-page-action--next"
                :disabled="isLastPage"
                @click="goToPage(currentPage + 1)"
            >Weiter</button>
        </div>
    </article>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import BlinkWiringGuide from './BlinkWiringGuide.vue'
import ledDescriptionImage from './projekt-blink-led-beschreibung.png'
import projektBlinkPdf from './projekt-blink.pdf?url'

const props = defineProps({
    embedded: {
        type: Boolean,
        default: false,
    },
    locationQuery: {
        type: Object,
        default: null,
    },
})
const emit = defineEmits(['navigate'])

const pages = [
    { number: 1, slug: 'ziel', title: 'Ziel' },
    { number: 2, slug: 'material', title: 'Material' },
    { number: 3, slug: 'widerstaende', title: 'Widerstände' },
    { number: 4, slug: 'farbcode', title: 'Farbcode' },
    { number: 5, slug: 'led-und-widerstand', title: 'LED und Widerstand' },
    { number: 6, slug: 'physik', title: 'Physik & Berechnung' },
    { number: 7, slug: 'breadboard', title: 'Breadboard' },
    { number: 8, slug: 'led-anschliessen', title: 'LED anschließen' },
    { number: 9, slug: 'programmieren', title: 'Programmieren' },
    { number: 10, slug: 'code-optimieren', title: 'Code optimieren' },
]
const pageCount = pages.length
const localPage = ref(1)
const sectionHeading = ref(null)
const currentPage = computed(() => {
    if (!props.locationQuery) return localPage.value

    return pages.find(page => page.slug === props.locationQuery.page)?.number ?? 1
})
const wiringStep = computed(() => {
    if (!props.locationQuery) return null

    const step = props.locationQuery.step
    return ['0', '1', '2', '3', '4'].includes(step) ? Number(step) : 0
})
const isFirstPage = computed(() => currentPage.value === 1)
const isLastPage = computed(() => currentPage.value === pageCount)

function goToPage(pageNumber) {
    const page = pages[pageNumber - 1]
    if (!page) return

    if (props.locationQuery) {
        if (props.locationQuery.page !== page.slug) emit('navigate', { page: page.slug })
    } else {
        localPage.value = pageNumber
    }
}

function goToWiringStep(step) {
    const page = pages[currentPage.value - 1]
    if (props.locationQuery && page.slug === 'led-anschliessen') {
        emit('navigate', { page: page.slug, step: String(step) })
    }
}

watch(currentPage, () => {
    const heading = sectionHeading.value
    heading?.focus({ preventScroll: true })
    heading?.scrollIntoView?.({ block: 'start', behavior: 'auto' })
}, { flush: 'post' })

const breadboardColumns = [
    { number: 1, x: 118 },
    { number: 2, x: 164 },
    { number: 3, x: 210 },
]
const upperHoleRows = [54, 63, 72, 81, 90]
const lowerHoleRows = [132, 141, 150, 159, 168]
const bandPositions = [64, 83, 102, 141]
const bandHexColors = {
    Rot: '#d32f2f',
    Braun: '#5d3a1a',
    Schwarz: '#202124',
    Orange: '#ef6c00',
    Gelb: '#f4c430',
    Grün: '#2e7d32',
    Blau: '#1565c0',
    Violett: '#7b1fa2',
    Grau: '#757575',
    Weiß: '#ffffff',
    Gold: '#c9a227',
    Silber: '#b8c2cc',
}

const colorReference = [
    { name: 'Schwarz', digit: '0', factor: '×1', tolerance: '–' },
    { name: 'Braun', digit: '1', factor: '×10', tolerance: '±1 %' },
    { name: 'Rot', digit: '2', factor: '×100', tolerance: '±2 %' },
    { name: 'Orange', digit: '3', factor: '×1.000', tolerance: '–' },
    { name: 'Gelb', digit: '4', factor: '×10.000', tolerance: '–' },
    { name: 'Grün', digit: '5', factor: '×100.000', tolerance: '±0,5 %' },
    { name: 'Blau', digit: '6', factor: '×1.000.000', tolerance: '±0,25 %' },
    { name: 'Violett', digit: '7', factor: '×10.000.000', tolerance: '±0,1 %' },
    { name: 'Grau', digit: '8', factor: '×100.000.000', tolerance: '±0,05 %' },
    { name: 'Weiß', digit: '9', factor: '×1.000.000.000', tolerance: '–' },
    { name: 'Gold', digit: 'keine', factor: '×0,1', tolerance: '±5 %' },
    { name: 'Silber', digit: 'keine', factor: '×0,01', tolerance: '±10 %' },
]

const resistors = [
    {
        value: '220 Ω',
        bands: ['Rot', 'Rot', 'Braun', 'Gold'],
        forProject: true,
    },
    {
        value: '1 kΩ',
        bands: ['Braun', 'Schwarz', 'Rot', 'Gold'],
        forProject: false,
    },
    {
        value: '10 kΩ',
        bands: ['Braun', 'Schwarz', 'Orange', 'Gold'],
        forProject: false,
    },
]

const blinkCode = [
    'from machine import Pin',
    'from time import sleep',
    'led = Pin(15, Pin.OUT)',
    'while True:',
    '    led.on()',
    '    sleep(0.5)',
    '    led.off()',
    '    sleep(0.5)',
].join('\n')

const optimizedBlinkCode = [
    '# Pin steuert den GPIO, sleep pausiert.',
    'from machine import Pin',
    'from time import sleep',
    '',
    '# GP15 ist der Anschluss am physischen Pin 20.',
    'led = Pin(15, Pin.OUT)',
    '',
    'try:',
    '    # Blinken, bis das Programm unterbrochen wird.',
    '    while True:',
    '        led.on()  # LED einschalten.',
    '        sleep(0.5)  # LED 0,5 Sekunden anlassen.',
    '        led.off()  # LED ausschalten.',
    '        sleep(0.5)  # LED 0,5 Sekunden auslassen.',
    'except KeyboardInterrupt:',
    '    # Reagiert auf Strg+C in der Kommandozeile.',
    '    print("Blinken beendet.")',
    'finally:',
    '    # Beim Verlassen der Schleife LED ausschalten.',
    '    led.off()',
].join('\n')

</script>

<style scoped>
.blink-explanation {
    --ink: #193247;
    --muted: #4a6374;
    --line: #cddbe4;
    --accent: #006b70;
    --active: #e0f3f0;
    --mono: 'Cascadia Code', Consolas, monospace;
    --blink-body-size: 1.125rem;
    --blink-control-size: 1.0625rem;
    --blink-note-size: 1rem;
    --blink-subheading-size: 1.25rem;
    width: min(100%, 1080px);
    margin-inline: auto;
    padding: clamp(14px, 2.4vw, 32px);
    border: 1px solid var(--line);
    border-radius: 16px;
    background: #f5f8fa;
    color: var(--ink);
    font: var(--blink-body-size)/1.55 'Segoe UI', sans-serif;
}
.blink-explanation--embedded {
    width: 100%;
    padding: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
}
.blink-explanation :is(h1, h2, h3, p, pre, ul, ol, dl, dd) {
    margin: 0;
}
.blink-explanation code {
    font-family: var(--mono);
    font-variant-ligatures: none;
}
.blink-topbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 16px;
    margin-bottom: 16px;
}
.blink-pdf-download {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    margin-inline-start: auto;
    padding: 8px 13px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--accent);
    font-size: var(--blink-control-size);
    font-weight: 700;
    text-decoration: none;
}
.blink-pdf-download:hover {
    background: var(--active);
    text-decoration: underline;
}
.blink-pdf-download:focus-visible {
    outline: 3px solid var(--accent);
    outline-offset: 3px;
}
.blink-header h1 {
    font-size: clamp(1.8rem, 3.6vw, 2.8rem);
    line-height: 1.1;
    letter-spacing: -.03em;
    font-weight: 780;
}
.blink-section .blink-lead {
    max-width: 20ch;
    margin-bottom: 16px;
    color: var(--ink);
    font-size: clamp(1.75rem, 3.8vw, 3.25rem);
    font-weight: 780;
    line-height: 1.07;
    letter-spacing: -.035em;
    text-wrap: balance;
}
.blink-section .blink-intro {
    max-width: 62ch;
    color: var(--muted);
}
.blink-section {
    min-width: 0;
    padding: clamp(12px, 2vw, 22px);
    border: 1px solid var(--line);
    border-radius: 12px;
    background: white;
}
.blink-section h2 {
    margin-bottom: 10px;
    font-size: clamp(1.5rem, 2.6vw, 1.9rem);
    font-weight: 760;
    line-height: 1.2;
    letter-spacing: -.015em;
    scroll-margin-top: 120px;
}
.blink-section h2:focus {
    outline: 2px solid var(--accent);
    outline-offset: 4px;
    border-radius: 4px;
}
.blink-section.blink-goal {
    overflow: hidden;
    padding: 0;
}
.blink-goal-stage {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr));
    align-items: center;
    gap: clamp(16px, 3vw, 36px);
    padding: clamp(20px, 4vw, 44px);
}
.blink-goal-copy {
    min-width: 0;
}
.blink-goal-copy h2 {
    display: inline-block;
    margin-bottom: 12px;
    color: var(--muted);
    font-size: var(--blink-subheading-size);
    font-weight: 700;
}
.blink-section .blink-lead strong {
    color: var(--accent);
}
.blink-goal-display {
    display: block;
    width: 100%;
    height: auto;
    max-height: 260px;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: var(--ink);
}
.blink-goal-definition {
    padding: 16px clamp(20px, 4vw, 44px);
    border-top: 1px solid var(--line);
    background: #f7fafc;
    color: var(--muted);
}
.blink-goal-definition strong {
    color: var(--ink);
}
.blink-explanation :where(button) {
    font: inherit;
    cursor: pointer;
}
.blink-explanation button:disabled {
    cursor: default;
}
.blink-explanation button:focus-visible {
    outline: 3px solid var(--accent);
    outline-offset: 3px;
}
.blink-page-nav {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 160px), 1fr));
    gap: 6px;
    margin-bottom: 14px;
}
.blink-page-button {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    min-height: 44px;
    padding: 8px 11px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--ink);
    font-size: var(--blink-control-size);
    font-weight: 700;
    line-height: 1.2;
    overflow-wrap: anywhere;
    text-align: left;
}
.blink-page-number {
    display: grid;
    flex: 0 0 24px;
    place-items: center;
    height: 24px;
    border: 1px solid currentColor;
    border-radius: 5px;
    font-size: .9375rem;
    font-variant-numeric: tabular-nums;
}
.blink-page-button:hover:not([aria-current]) {
    background: #eaf4f3;
    border-color: #8bbdb8;
}
.blink-page-button[aria-current="step"] {
    background: var(--accent);
    border-color: var(--accent);
    color: white;
}
.blink-page-actions {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: 10px;
    margin-top: 14px;
}
.blink-page-action {
    min-height: 44px;
    padding: 8px 18px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--ink);
    font-size: var(--blink-control-size);
    font-weight: 700;
}
.blink-page-action:hover:not(:disabled) {
    background: #eaf4f3;
    border-color: #8bbdb8;
}
.blink-page-action--next {
    border-color: var(--accent);
    background: var(--accent);
    color: white;
}
.blink-page-action--next:hover:not(:disabled) {
    border-color: #00565a;
    background: #00565a;
}
.blink-page-action:disabled {
    border-color: var(--line);
    background: #eef3f6;
    color: #6b8090;
}
.blink-page-status {
    min-width: 0;
    color: var(--ink);
    font-size: var(--blink-note-size);
    font-weight: 650;
    font-variant-numeric: tabular-nums;
    text-align: center;
}
.parts-list {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px 16px;
    padding: 0;
    list-style: none;
}
.parts-list li {
    position: relative;
    padding: 9px 11px 9px 28px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #f7fafc;
    color: var(--muted);
}
.parts-list li::before {
    content: '';
    position: absolute;
    left: 12px;
    top: 19px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--accent);
}
.parts-list strong {
    color: var(--ink);
}
.resistor-intro {
    max-width: 78ch;
    color: var(--muted);
}
.resistor-intro strong {
    color: var(--ink);
}
.blink-section .resistor-list {
    display: grid;
    gap: 8px;
    margin-top: 10px;
    padding: 0;
    list-style: none;
}
.resistor-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px 18px;
    padding: 10px 12px;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: #fafcfd;
}
.resistor-row--project {
    border-color: #7ab8b1;
    background: #f1faf8;
}
.resistor-drawing {
    flex: 0 1 168px;
    inline-size: clamp(132px, 32vw, 168px);
    block-size: auto;
    min-inline-size: 120px;
}
.resistor-details {
    flex: 1 1 220px;
    min-inline-size: 0;
}
.resistor-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 10px;
}
.resistor-value {
    color: var(--ink);
    font-size: var(--blink-subheading-size);
    font-weight: 780;
}
.resistor-tag {
    display: inline-block;
    padding: 2px 8px;
    border: 1px solid var(--line);
    border-radius: 999px;
    background: #f1f5f8;
    color: var(--muted);
    font-size: var(--blink-note-size);
    font-weight: 650;
    line-height: 1.35;
}
.resistor-tag--project {
    border-color: #9dcac5;
    background: var(--active);
    color: #155654;
}
.resistor-colors {
    margin-top: 4px;
    color: var(--ink);
    font-weight: 650;
    overflow-wrap: break-word;
}
.resistor-colors-label {
    color: var(--muted);
    font-weight: 500;
}
.resistor-lead {
    max-width: 62ch;
    color: var(--ink);
}
.blink-section .section-subheading {
    margin-top: 16px;
    margin-bottom: 8px;
    font-size: var(--blink-subheading-size);
    font-weight: 730;
}
.blink-section .lookup-steps {
    display: grid;
    gap: 8px;
    margin-top: 4px;
    padding-inline-start: 1.4rem;
    color: var(--ink);
}
.blink-section .lookup-steps li {
    padding-inline-start: 2px;
}
.blink-reference {
    margin-top: 16px;
    padding: 0 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
}
.blink-reference summary {
    min-height: 44px;
    padding-block: 10px;
    color: var(--accent);
    font-weight: 700;
    cursor: pointer;
}
.blink-reference summary:focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 2px;
}
.color-table-wrap {
    max-width: 100%;
    overflow-x: auto;
    border-radius: 8px;
}
.color-table {
    width: 100%;
    border-collapse: collapse;
    color: var(--ink);
    font-size: var(--blink-note-size);
    text-align: left;
}
.color-table th,
.color-table td {
    padding: 9px 12px;
    border: 1px solid var(--line);
}
.color-table thead th {
    background: #eaf2f6;
    font-weight: 700;
    line-height: 1.3;
}
.color-table tbody th {
    font-weight: 650;
    white-space: nowrap;
}
.color-table td {
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.color-table tbody tr:nth-child(even) {
    background: #f7fafc;
}
.color-swatch {
    display: inline-block;
    width: 16px;
    height: 16px;
    margin-right: 10px;
    border: 1px solid rgba(25, 50, 71, 0.4);
    border-radius: 50%;
    vertical-align: -3px;
}
.blink-section .color-table-note {
    max-width: 66ch;
    margin-bottom: 10px;
    color: var(--muted);
    font-size: var(--blink-note-size);
}
.color-table-note strong {
    color: var(--ink);
}
.blink-section .color-table-wrap + .color-table-note {
    margin-top: 10px;
}
@media (max-width: 580px) {
    .color-table th,
    .color-table td {
        padding: 6px 4px;
        white-space: normal;
        overflow-wrap: anywhere;
    }
    .color-swatch {
        width: 12px;
        height: 12px;
        margin-right: 4px;
        vertical-align: -1px;
    }
}
.component-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}
.component-card {
    min-width: 0;
    display: grid;
    align-content: start;
    gap: 10px;
    padding: 12px 14px;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #f7fafc;
}
.component-card h3 {
    font-size: var(--blink-subheading-size);
    font-weight: 730;
}
.symbol-drawing {
    display: block;
    width: 100%;
    max-width: 260px;
    height: auto;
    margin-inline: auto;
}
.fact-list {
    display: grid;
    gap: 6px;
    padding-inline-start: 1.25rem;
    color: var(--ink);
}
.fact-list strong {
    color: var(--ink);
}
.physics-layout {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr));
    align-items: start;
    gap: 20px;
}
.physics-layout > div {
    min-width: 0;
}
.blink-section .physics-layout > div > .section-subheading:first-child {
    margin-top: 0;
}
.physics-layout var {
    font-family: var(--mono);
    font-style: normal;
    font-weight: 700;
}
.physics-copy,
.physics-steps,
.physics-givens {
    max-width: 62ch;
}
.blink-section .physics-givens {
    display: grid;
    gap: 4px;
    padding-inline-start: 1.4rem;
}
.physics-diagram {
    max-width: 62ch;
    margin: 14px 0 0;
    padding: 8px 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #f7fafc;
}
.physics-diagram svg {
    display: block;
    width: min(100%, 360px);
    height: auto;
    margin-inline: auto;
}
.physics-diagram figcaption {
    margin-top: 6px;
    color: var(--muted);
    font-size: var(--blink-note-size);
    text-align: center;
}
.blink-section .physics-steps {
    display: grid;
    gap: 10px;
    margin-bottom: 18px;
    padding: 0;
    list-style: none;
}
.physics-steps li {
    min-width: 0;
    padding: 12px 14px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #f7fafc;
}
.physics-steps .section-subheading {
    margin-top: 0;
}
.physics-steps .physics-rule {
    margin-bottom: 5px;
    color: #155654;
}
.physics-steps .physics-equation {
    margin-top: 8px;
    color: #155654;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}
.physics-steps .physics-unit {
    margin-top: 4px;
    color: var(--muted);
    font-size: var(--blink-note-size);
}
.led-description {
    margin: 0 0 12px;
}
.led-description img {
    display: block;
    max-width: 100%;
    height: auto;
}
.led-description figcaption {
    margin-top: 6px;
    color: var(--muted);
    font-size: var(--blink-note-size);
}
.blink-section .example-disclaimer {
    max-width: 68ch;
    margin-bottom: 10px;
    color: var(--muted);
    font-size: var(--blink-note-size);
}
.blink-section .value-list {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
    margin-bottom: 10px;
    padding: 0;
    list-style: none;
}
.value-list li {
    padding: 8px 10px;
    border: 1px solid var(--line);
    border-radius: 7px;
    background: white;
    font-size: var(--blink-note-size);
}
.calc-box {
    margin-top: 10px;
    padding: 10px 12px;
    border: 1px solid #9dcac5;
    border-radius: 8px;
    background: white;
}
.calc-formula {
    margin-top: 6px;
    color: #155654;
    font-size: clamp(1.125rem, 2.3vw, 1.35rem);
    font-weight: 750;
    overflow-wrap: anywhere;
}
.calc-note {
    margin-top: 6px;
    color: var(--muted);
    font-size: var(--blink-note-size);
}
.breadboard-layout {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 290px), 1fr));
    align-items: start;
    gap: 14px;
    margin-top: 4px;
}
.breadboard-figure {
    min-width: 0;
    margin: 0;
    padding: 10px;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #f7fafc;
}
.breadboard-drawing {
    display: block;
    width: 100%;
    max-width: 520px;
    height: auto;
    margin-inline: auto;
}
.breadboard-facts {
    gap: 8px;
    line-height: 1.55;
}
.diagram-legend {
    margin-top: 6px;
    color: var(--muted);
    font-size: var(--blink-note-size);
    line-height: 1.4;
    text-align: center;
}
.blink-wiring > h2 {
    width: fit-content;
    margin-bottom: 14px;
}
.usb-warning {
    margin-bottom: 16px;
    padding: 12px 14px;
    border: 1px solid #b45309;
    border-radius: 10px;
    background: #fff8e6;
    color: #3f2804;
}
.usb-warning-title {
    color: #7c2d12;
    font-size: var(--blink-subheading-size);
    font-weight: 800;
    line-height: 1.25;
}
.usb-warning-text {
    margin-top: 5px;
    color: #3f2804;
    line-height: 1.45;
}
.usb-warning-text strong {
    color: #7c2d12;
}
.wiring-notes {
    display: grid;
    gap: 10px;
    max-width: 72ch;
    padding-bottom: 14px;
    color: var(--muted);
}
.wiring-notes strong {
    color: var(--ink);
}
.code-card {
    overflow: hidden;
    margin-top: 12px;
    border: 1px solid #afc5d2;
    border-radius: 10px;
    background: #f4f8fa;
}
.code-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 12px;
    padding: 6px 10px 6px 14px;
    background: #19384e;
    color: white;
}
.code-label {
    font-size: var(--blink-note-size);
    font-weight: 700;
}
.code-example {
    max-width: 100%;
    margin: 0;
    padding: 14px 16px;
    overflow-x: auto;
    background: #162f41;
    color: #f0f7fb;
    font: var(--blink-control-size)/1.65 var(--mono);
    white-space: pre;
    tab-size: 4;
}
.code-notes {
    display: grid;
    margin-top: 10px;
}
.code-notes dl,
.code-notes dd {
    margin: 0;
}
.code-notes > div {
    display: grid;
    gap: 2px 16px;
    padding-block: 8px;
    border-bottom: 1px solid var(--line);
}
.code-notes > div:last-child {
    border-bottom: 0;
}
.code-notes dt {
    color: #155654;
    font-size: var(--blink-note-size);
    font-weight: 700;
    overflow-wrap: anywhere;
}
.code-notes dt code {
    color: inherit;
}
.code-notes dd {
    color: var(--ink);
}
.code-notes dd code,
.info-card code {
    font-size: .88em;
    font-weight: 600;
}
.blink-section .code-test-note {
    margin-top: 12px;
    color: var(--muted);
}
.thonny-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-top: 12px;
}
.info-card {
    display: grid;
    align-content: start;
    gap: 7px;
    padding: 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #f7fafc;
}
.info-card h3 {
    font-size: var(--blink-subheading-size);
    font-weight: 730;
}
.info-card p,
.card-list {
    color: var(--ink);
}
.card-list {
    display: grid;
    gap: 5px;
    padding-inline-start: 1.3rem;
}
.info-hint {
    color: var(--muted);
}
@media (min-width: 680px) {
    .code-notes > div {
        grid-template-columns: minmax(0, 36ch) minmax(0, 1fr);
        align-items: baseline;
    }
}
@media (max-width: 780px) {
    .component-grid,
    .blink-section .value-list {
        grid-template-columns: minmax(0, 1fr);
    }
}
@media (max-width: 640px) {
    .parts-list,
    .thonny-grid {
        grid-template-columns: minmax(0, 1fr);
    }
    .resistor-row {
        gap: 8px 12px;
    }
}
</style>
