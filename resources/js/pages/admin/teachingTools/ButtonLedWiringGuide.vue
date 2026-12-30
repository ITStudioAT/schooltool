<template>
    <div class="button-led-wiring-guide">
        <a
            v-if="!isExtension && !isDetailMode"
            class="wiring-jump"
            :href="`#${currentGuideId}`"
            @click="jumpToCurrentGuide"
        >Zur aktuellen Live-Anleitung</a>

        <div class="wiring-layout">
            <ol v-if="!isExtension && !isDetailMode" class="wiring-steps" aria-label="Aufbauschritte">
                <li v-for="step in steps" :key="step.number">
                    <button
                        type="button"
                        class="wiring-step"
                        :aria-current="activeStep === step.number ? 'step' : undefined"
                        @click="selectStep(step.number)"
                    >{{ step.number }} · {{ step.title }}</button>
                </li>
            </ol>

            <figure class="wiring-board">
                <div class="wiring-drawing-stage">
                    <svg
                        class="wiring-board__drawing"
                        :viewBox="diagramViewBox"
                        :style="diagramStyle"
                        role="img"
                        :aria-label="diagramAriaLabel"
                        focusable="false"
                    >
                        <rect x="40" y="46" :width="isExtension ? 825 : 730" height="266" rx="14" fill="#edf1f0" stroke="#a5b7ba" stroke-width="2" />

                        <g data-power-rails>
                            <path :d="`M58 54H${railRightX}M58 68H${railRightX}`" fill="none" stroke-width="1.4" />
                            <path :d="`M58 54H${railRightX}`" stroke="#cf938d" stroke-width="1.4" />
                            <path :d="`M58 68H${railRightX}`" stroke="#7ea7cf" stroke-width="1.4" />
                            <path :d="`M58 296H${railRightX}`" stroke="#7ea7cf" stroke-width="1.4" />
                            <path :d="`M58 305H${railRightX}`" stroke="#cf938d" stroke-width="1.4" />
                            <g fill="#778589">
                                <template v-for="column in boardColumns" :key="`rail-${column.number}`">
                                    <circle :cx="column.x" cy="54" r="1.9" />
                                    <circle :cx="column.x" cy="68" r="1.9" />
                                    <circle :cx="column.x" cy="296" r="1.9" />
                                    <circle :cx="column.x" cy="305" r="1.9" />
                                </template>
                            </g>
                            <g font-size="13" font-weight="700" text-anchor="middle">
                                <text :x="railLabelX" y="59" fill="#b3534c">+</text>
                                <text :x="railLabelX" y="310" fill="#4d7ea8">−</text>
                            </g>
                        </g>

                        <path :d="isExtension ? 'M40 154H865V184H40Z' : 'M40 154H770V184H40Z'" fill="#dbe3e3" />

                        <g stroke-width="10" stroke-linecap="round" opacity=".26" fill="none">
                            <path
                                v-for="strip in highlightedStrips"
                                :key="strip.key"
                                :d="strip.path"
                                :class="`strip-highlight--${strip.tone}`"
                            />
                        </g>

                        <g data-breadboard-holes>
                            <template v-for="column in boardColumns" :key="`holes-${column.number}`">
                                <circle
                                    v-for="row in rows"
                                    :key="`rim-${row.label}`"
                                    :cx="column.x"
                                    :cy="row.y"
                                    r="4.2"
                                    fill="#c8d1d1"
                                />
                                <circle
                                    v-for="row in rows"
                                    :key="`hole-${row.label}`"
                                    :cx="column.x"
                                    :cy="row.y"
                                    r="2.5"
                                    fill="#566568"
                                />
                            </template>
                        </g>

                        <g fill="#193247" font-weight="700" text-anchor="middle">
                            <text v-for="row in rows" :key="row.label" x="22" :y="row.y + 5" font-size="14.5">{{ row.label }}</text>
                        </g>
                        <g font-size="13" font-weight="700" text-anchor="middle" data-column-labels>
                            <template v-for="column in labelledColumns" :key="`label-${column.number}`">
                                <text
                                    :x="column.x"
                                    y="35"
                                    :data-column="column.number"
                                    :fill="columnLabelColor(column.number)"
                                >{{ column.number }}</text>
                                <circle
                                    v-if="columnTone(column.number)"
                                    :cx="column.x"
                                    cy="41"
                                    r="2.5"
                                    :fill="columnLabelColor(column.number)"
                                />
                            </template>
                        </g>
                        <text x="548" y="173" fill="#4a6374" font-size="12" font-weight="700" text-anchor="middle">Mittelgraben</text>

                        <g v-if="!isPreparation" data-diagram-pico>
                            <rect x="62" y="103" width="386" height="135" rx="9" fill="#155640" stroke="#103f33" stroke-width="2" />

                            <g data-usb-socket>
                                <rect x="32" y="151" width="46" height="36" rx="4" fill="#b8c5c6" stroke="#5f7378" stroke-width="2" />
                                <rect x="32" y="158" width="18" height="22" rx="2" fill="#5c6f73" />
                                <rect x="34" y="162" width="12" height="4" rx="1" fill="#c2ced1" />
                                <text x="64" y="173" fill="#193247" font-size="10.5" font-weight="700" text-anchor="middle">USB</text>
                            </g>

                            <rect x="152" y="164" width="22" height="18" rx="3" fill="#cbd5e1" stroke="#4a6374" />
                            <rect x="186" y="158" width="54" height="46" rx="5" fill="#1d3134" stroke="#3b6962" stroke-width="1.5" />

                            <g v-if="isUsbConnected" data-usb-cable="connected">
                                <path
                                    d="M17 169C7 169 7 179 7 189V300C7 308 12 312 20 312"
                                    fill="none"
                                    stroke="#252b32"
                                    stroke-width="6.5"
                                    stroke-linecap="round"
                                />
                                <rect x="28" y="159" width="10" height="20" rx="2" fill="#9aa8ab" stroke="#5f7378" stroke-width="1.2" />
                                <rect x="12" y="154" width="20" height="30" rx="4" fill="#293740" stroke="#152027" stroke-width="1.5" />
                            </g>

                            <circle
                                v-if="isSimulationClosed"
                                cx="106"
                                cy="196"
                                r="15"
                                fill="#4ade80"
                                opacity=".34"
                            />
                            <circle
                                cx="106"
                                cy="196"
                                r="8"
                                :fill="isSimulationClosed ? '#4ade80' : '#2f5749'"
                                :stroke="isSimulationClosed ? '#dcfce7' : '#8fc4b0'"
                                stroke-width="2"
                                :data-board-led="isSimulationClosed ? 'an' : 'aus'"
                            />
                            <path d="M115 196H121" stroke="#99f6e4" stroke-width="1.6" stroke-linecap="round" />
                            <text x="125" y="200" fill="#e0f3f0" font-size="11" font-weight="700">Board-LED</text>

                            <text x="248" y="150" fill="#d5efdf" font-size="12.5">Raspberry Pi</text>
                            <text x="248" y="172" fill="#ffffff" font-size="20" font-weight="700">Pico 2</text>

                            <g data-pico-pads="C">
                                <circle
                                    v-for="column in picoColumns"
                                    :key="`pad-c-${column.number}`"
                                    :cx="column.x"
                                    cy="112"
                                    r="5.2"
                                    fill="#dbba6a"
                                />
                            </g>
                            <g data-pico-pads="H">
                                <circle
                                    v-for="column in picoColumns"
                                    :key="`pad-h-${column.number}`"
                                    :cx="column.x"
                                    cy="226"
                                    r="5.2"
                                    fill="#dbba6a"
                                />
                            </g>
                            <g fill="#204839">
                                <template v-for="column in picoColumns" :key="`pad-hole-${column.number}`">
                                    <circle :cx="column.x" cy="112" r="2.5" />
                                    <circle :cx="column.x" cy="226" r="2.5" />
                                </template>
                            </g>

                            <circle cx="146" cy="112" r="8.5" fill="none" stroke="#fca5a5" stroke-width="2.2" />
                            <circle cx="374" cy="226" r="8.5" fill="none" stroke="#5eead4" stroke-width="2.2" />
                            <circle cx="393" cy="226" r="8.5" fill="none" stroke="#e2e8f0" stroke-width="2.2" />

                            <g fill="none" stroke-linecap="round" stroke-width="1.5">
                                <path d="M118 120L138 114" stroke="#fca5a5" />
                                <path d="M350 199L368 216" stroke="#99f6e4" />
                                <path d="M406 172L395 215" stroke="#e2e8f0" />
                            </g>
                            <g text-anchor="middle">
                                <text x="104" y="126" fill="#ffffff" font-size="13" font-weight="700">3V3</text>
                                <text x="104" y="141" fill="#e0f3f0" font-size="11">Pin 36</text>
                                <text x="104" y="156" fill="#fca5a5" font-size="11" font-weight="700">C5</text>

                                <text x="344" y="164" fill="#ffffff" font-size="13" font-weight="700">GP13</text>
                                <text x="344" y="179" fill="#e0f3f0" font-size="11">Pin 17</text>
                                <text x="344" y="194" fill="#99f6e4" font-size="11" font-weight="700">H17</text>

                                <text x="410" y="138" fill="#ffffff" font-size="13" font-weight="700">GND</text>
                                <text x="410" y="153" fill="#e0f3f0" font-size="11">Pin 18</text>
                                <text x="410" y="168" fill="#ffffff" font-size="11" font-weight="700">H18</text>
                            </g>

                            <g v-if="isExtension" data-gp15-marker>
                                <circle cx="431" cy="226" r="8.5" fill="none" stroke="#7dd3fc" stroke-width="2.2" />
                                <g text-anchor="middle">
                                    <text x="424" y="187" fill="#ffffff" font-size="12" font-weight="700">GP15</text>
                                    <text x="424" y="200" fill="#e0f3f0" font-size="10.5">Pin 20</text>
                                    <text x="424" y="213" fill="#7dd3fc" font-size="11" font-weight="700">H20</text>
                                </g>
                            </g>
                        </g>

                        <g v-if="activeStep >= 2" data-part="button">
                            <rect x="647" y="136" width="62" height="66" rx="8" fill="#334348" stroke="#202d32" stroke-width="2" data-button-housing />
                            <rect x="657" y="149" width="42" height="38" rx="6" fill="#4c5c61" />
                            <circle cx="678" cy="169" r="14" :fill="isSimulationClosed ? '#a67457' : '#785243'" stroke="#322623" stroke-width="2" />
                            <path
                                v-if="isSimulationClosed"
                                d="M667 169H689"
                                fill="none"
                                stroke="#ffffff"
                                stroke-width="3"
                                stroke-linecap="round"
                            />
                            <path
                                v-else
                                d="M667 169H672 M684 169H689 M672 169L682 162"
                                fill="none"
                                stroke="#f3e9e2"
                                stroke-width="2.2"
                                stroke-linecap="round"
                            />
                            <g fill="#e2e8f0" stroke="#202d32" stroke-width="1.2">
                                <circle
                                    v-for="leg in buttonLegs"
                                    :key="leg.key"
                                    :cx="leg.x"
                                    :cy="leg.y"
                                    r="4.8"
                                    :data-leg="leg.key"
                                />
                            </g>

                            <g v-if="!isExtension">
                                <g fill="none" stroke="#4a6374" stroke-width="1.5" stroke-linecap="round">
                                    <path d="M720 122L663 143" />
                                    <path d="M714 214L702 196" />
                                </g>
                                <g fill="#ffffff" stroke="#b8c4c6" stroke-width="1.2">
                                    <rect data-pair-card="1" x="714" y="86" width="54" height="36" rx="8" />
                                    <rect data-pair-card="2" x="714" y="206" width="54" height="36" rx="8" />
                                </g>
                                <g text-anchor="middle">
                                    <text x="741" y="103" fill="#193247" font-size="12" font-weight="700">Paar 1</text>
                                    <text x="741" y="118" fill="#4a6374" font-size="11">E32/F32</text>
                                    <text x="741" y="223" fill="#193247" font-size="12" font-weight="700">Paar 2</text>
                                    <text x="741" y="238" fill="#4a6374" font-size="11">E34/F34</text>
                                </g>
                            </g>
                        </g>

                        <g v-if="activeStep >= 4" data-jumper="power">
                            <path
                                d="M146 95C146 89 151 86.5 158 86.5H590C597 86.5 602 89 602 95"
                                fill="none"
                                stroke="#cb3d3c"
                                stroke-width="5"
                                stroke-linecap="round"
                            />
                            <circle cx="146" cy="95" r="5.5" fill="#cb3d3c" stroke="#ffffff" stroke-width="1.5" data-endpoint="B5" />
                            <circle cx="602" cy="95" r="5.5" fill="#cb3d3c" stroke="#ffffff" stroke-width="1.5" data-endpoint="B29" />
                            <rect x="337" y="78.75" width="74" height="15.5" rx="7.75" fill="#ffffff" stroke="#cb3d3c" stroke-width="1.2" data-badge="power" />
                            <text x="374" y="90" fill="#b32b2b" font-size="11" font-weight="700" text-anchor="middle">B5 → B29</text>
                        </g>

                        <g v-if="activeStep >= 4" data-resistor="pullup">
                            <path d="M602 129H659" fill="none" stroke="#647074" stroke-width="3" stroke-linecap="round" data-leads />
                            <rect x="612.5" y="123.5" width="36" height="11" rx="5.5" fill="#cde4e4" stroke="#537573" stroke-width="1.2" data-resistor-body />
                            <g stroke-width="3.5">
                                <line x1="619.5" y1="124.5" x2="619.5" y2="133.5" stroke="#815338" data-band />
                                <line x1="625.5" y1="124.5" x2="625.5" y2="133.5" stroke="#252b32" data-band />
                                <line x1="631.5" y1="124.5" x2="631.5" y2="133.5" stroke="#252b32" data-band />
                                <line x1="637.5" y1="124.5" x2="637.5" y2="133.5" stroke="#bf493d" data-band />
                                <line x1="643.5" y1="124.5" x2="643.5" y2="133.5" stroke="#815338" data-band />
                            </g>
                            <circle cx="602" cy="129" r="5" fill="#475569" stroke="#ffffff" stroke-width="1.3" data-endpoint="D29" />
                            <circle cx="659" cy="129" r="5" fill="#475569" stroke="#ffffff" stroke-width="1.3" data-endpoint="D32" />
                            <rect x="574" y="103" width="115" height="16" rx="8" fill="#ffffff" stroke="#537573" stroke-width="1.2" data-badge="pullup" />
                            <text x="612" y="114.5" fill="#193247" font-size="10.5" font-weight="700" text-anchor="middle">D29 → D32</text>
                            <text x="666" y="114.5" fill="#4a6374" font-size="10.5" font-weight="700" text-anchor="middle">10 kΩ</text>
                        </g>

                        <g v-if="activeStep >= 3" data-jumper="gp13">
                            <path
                                d="M374 246C374 253 380 260 390 260H586C596 260 602 253 602 246"
                                fill="none"
                                stroke="#006b70"
                                stroke-width="5"
                                stroke-linecap="round"
                            />
                            <circle cx="374" cy="246" r="5.5" fill="#006b70" stroke="#ffffff" stroke-width="1.5" data-endpoint="I17" />
                            <circle cx="602" cy="246" r="5.5" fill="#006b70" stroke="#ffffff" stroke-width="1.5" data-endpoint="I29" />
                            <rect x="376" y="252.3" width="72" height="15" rx="7.5" fill="#ffffff" stroke="#006b70" stroke-width="1.2" data-badge="gp13" />
                            <text x="412" y="263.2" fill="#006b70" font-size="11" font-weight="700" text-anchor="middle">I17 → I29</text>
                        </g>

                        <g v-if="activeStep >= 3" data-resistor="series">
                            <path d="M602 274H659" fill="none" stroke="#647074" stroke-width="3" stroke-linecap="round" data-leads />
                            <rect x="612.5" y="268.5" width="36" height="11" rx="5.5" fill="#cde4e4" stroke="#537573" stroke-width="1.2" data-resistor-body />
                            <g stroke-width="3.5">
                                <line x1="619.5" y1="269.5" x2="619.5" y2="278.5" stroke="#815338" data-band />
                                <line x1="625.5" y1="269.5" x2="625.5" y2="278.5" stroke="#252b32" data-band />
                                <line x1="631.5" y1="269.5" x2="631.5" y2="278.5" stroke="#252b32" data-band />
                                <line x1="637.5" y1="269.5" x2="637.5" y2="278.5" stroke="#bf493d" data-band />
                                <line x1="643.5" y1="269.5" x2="643.5" y2="278.5" stroke="#815338" data-band />
                            </g>
                            <circle cx="602" cy="274" r="5" fill="#475569" stroke="#ffffff" stroke-width="1.3" data-endpoint="J29" />
                            <circle cx="659" cy="274" r="5" fill="#475569" stroke="#ffffff" stroke-width="1.3" data-endpoint="J32" />
                            <rect x="612" y="248.5" width="100" height="15" rx="7.5" fill="#ffffff" stroke="#537573" stroke-width="1.2" data-badge="series" />
                            <text x="645" y="259" fill="#193247" font-size="10.5" font-weight="700" text-anchor="middle">J29 → J32</text>
                            <text x="690" y="259" fill="#4a6374" font-size="10.5" font-weight="700" text-anchor="middle">10 kΩ</text>
                        </g>

                        <g v-if="activeStep >= 5" data-jumper="gnd">
                            <path
                                d="M393 274C393 285 399 287 409 287H681C691 287 697 285 697 274"
                                fill="none"
                                stroke="#193247"
                                stroke-width="5"
                                stroke-linecap="round"
                            />
                            <circle cx="393" cy="274" r="5.5" fill="#193247" stroke="#ffffff" stroke-width="1.5" data-endpoint="J18" />
                            <circle cx="697" cy="274" r="5.5" fill="#193247" stroke="#ffffff" stroke-width="1.5" data-endpoint="J34" />
                            <rect x="554" y="282" width="68" height="12" rx="6" fill="#ffffff" stroke="#193247" stroke-width="1.1" data-badge="gnd" />
                            <text x="588" y="291" fill="#193247" font-size="10" font-weight="700" text-anchor="middle">J18 → J34</text>
                        </g>

                        <g v-if="isExtension" data-extension-branch="gp15-led">
                            <g data-jumper="gp15">
                                <path
                                    d="M431 246C450 246 459.5 250 459.5 232V196C459.5 186 466 186 476 186H560C580 186 588 192 588 204C588 211 592 213 600 213H706C719 213 724 209 724 198V162C724 152 720 146 716 146"
                                    fill="none"
                                    stroke="#006b70"
                                    stroke-width="5"
                                    stroke-linecap="round"
                                />
                                <circle cx="431" cy="246" r="5.5" fill="#006b70" stroke="#ffffff" stroke-width="1.5" data-endpoint="I20" />
                                <circle cx="716" cy="146" r="5.5" fill="#006b70" stroke="#ffffff" stroke-width="1.5" data-endpoint="E35" />
                                <rect x="600" y="205.5" width="78" height="15" rx="7.5" fill="#ffffff" stroke="#006b70" stroke-width="1.2" data-badge="gp15" />
                                <text x="639" y="216.5" fill="#006b70" font-size="10.5" font-weight="700" text-anchor="middle">I20 → E35</text>
                            </g>

                            <g data-resistor="led-series">
                                <path d="M716 78H811" fill="none" stroke="#647074" stroke-width="3" stroke-linecap="round" data-leads />
                                <rect x="745.5" y="72.5" width="36" height="11" rx="5.5" fill="#cde4e4" stroke="#537573" stroke-width="1.2" data-resistor-body />
                                <g stroke-width="3.5">
                                    <line x1="752.5" y1="73.5" x2="752.5" y2="82.5" stroke="#e67e22" data-band />
                                    <line x1="758.5" y1="73.5" x2="758.5" y2="82.5" stroke="#e67e22" data-band />
                                    <line x1="764.5" y1="73.5" x2="764.5" y2="82.5" stroke="#252b32" data-band />
                                    <line x1="770.5" y1="73.5" x2="770.5" y2="82.5" stroke="#815338" data-band />
                                    <line x1="776.5" y1="73.5" x2="776.5" y2="82.5" stroke="#815338" data-band />
                                </g>
                                <circle cx="716" cy="78" r="5" fill="#475569" stroke="#ffffff" stroke-width="1.3" data-endpoint="A35" />
                                <circle cx="811" cy="78" r="5" fill="#475569" stroke="#ffffff" stroke-width="1.3" data-endpoint="A40" />
                                <text x="763.5" y="97" fill="#193247" font-size="11" font-weight="700" text-anchor="middle">330 Ω</text>
                            </g>

                            <g data-external-led="red">
                                <path d="M811 129L816 119M830 129L825 119" fill="none" stroke="#7d9197" stroke-width="2.5" stroke-linecap="round" />
                                <circle v-if="isSimulationClosed" cx="820.5" cy="120" r="16" fill="#f87171" opacity=".35" />
                                <circle
                                    cx="820.5" cy="120" r="10.5"
                                    :fill="isSimulationClosed ? '#ff4d55' : '#c72f35'"
                                    :stroke="isSimulationClosed ? '#fee2e2' : '#7f1d1d'"
                                    stroke-width="1.8"
                                    :data-external-led-body="isSimulationClosed ? 'an' : 'aus'"
                                />
                                <path d="M815 114a7 7 0 0 1 4.5-2.5" fill="none" stroke="#fca5a5" stroke-width="1.6" stroke-linecap="round" />
                                <path d="M828 113V127" stroke="#7f1d1d" stroke-width="2" stroke-linecap="round" />
                                <circle cx="811" cy="129" r="4.8" fill="#e2e8f0" stroke="#202d32" stroke-width="1.2" data-leg="D40" />
                                <circle cx="830" cy="129" r="4.8" fill="#e2e8f0" stroke="#202d32" stroke-width="1.2" data-leg="D41" />
                                <g fill="#193247" font-weight="700" text-anchor="middle">
                                    <text x="820.5" y="105" font-size="10.5">Rote LED</text>
                                    <text x="811" y="144.5" font-size="10.5">+</text>
                                    <text x="843" y="132.5" font-size="12">−</text>
                                </g>
                            </g>

                            <g data-jumper="gnd-led">
                                <path
                                    d="M830 146C842 146 846 152 846 160V224C846 232 841 236 833 236H714C702 236 697 234 697 226"
                                    fill="none"
                                    stroke="#193247"
                                    stroke-width="5"
                                    stroke-linecap="round"
                                />
                                <circle cx="830" cy="146" r="5.5" fill="#193247" stroke="#ffffff" stroke-width="1.5" data-endpoint="E41" />
                                <circle cx="697" cy="226" r="5.5" fill="#193247" stroke="#ffffff" stroke-width="1.5" data-endpoint="H34" />
                                <rect x="748" y="228.5" width="78" height="15" rx="7.5" fill="#ffffff" stroke="#193247" stroke-width="1.1" data-badge="gnd-led" />
                                <text x="787" y="239.5" fill="#193247" font-size="10.5" font-weight="700" text-anchor="middle">E41 → H34</text>
                            </g>
                        </g>

                        <g v-if="isPreparation" data-loose-pico>
                            <rect x="40" y="318" width="730" height="54" rx="10" fill="#f7fafc" stroke="#cddbe4" />
                            <rect x="62" y="324" width="222" height="42" rx="6" fill="#155640" stroke="#103f33" stroke-width="1.5" />
                            <rect x="48" y="334" width="18" height="22" rx="3" fill="#b8c5c6" stroke="#5f7378" stroke-width="1.5" />
                            <rect x="48" y="339" width="8" height="12" fill="#768f94" />
                            <g data-loose-pico-pads="top">
                                <circle
                                    v-for="padX in loosePicoPadXs"
                                    :key="`loose-top-${padX}`"
                                    :cx="padX"
                                    cy="329"
                                    r="3.3"
                                    fill="#dbba6a"
                                />
                            </g>
                            <g data-loose-pico-pads="bottom">
                                <circle
                                    v-for="padX in loosePicoPadXs"
                                    :key="`loose-bottom-${padX}`"
                                    :cx="padX"
                                    cy="361"
                                    r="3.3"
                                    fill="#dbba6a"
                                />
                            </g>
                            <g fill="#204839">
                                <circle
                                    v-for="padX in loosePicoPadXs"
                                    :key="`loose-dot-top-${padX}`"
                                    :cx="padX"
                                    cy="329"
                                    r="1.4"
                                />
                                <circle
                                    v-for="padX in loosePicoPadXs"
                                    :key="`loose-dot-bottom-${padX}`"
                                    :cx="padX"
                                    cy="361"
                                    r="1.4"
                                />
                            </g>
                            <text x="300" y="342" fill="#193247" font-size="15.5" font-weight="700">Noch nicht eingesteckt</text>
                            <text x="300" y="362" fill="#4a6374" font-size="12.5">Pico 2 · USB links · USB-Kabel abgezogen</text>
                        </g>
                        <g v-else>
                            <rect x="40" y="318" :width="isExtension ? 825 : 730" height="54" rx="10" fill="#f7fafc" stroke="#cddbe4" />
                            <text x="56" y="340" fill="#193247" font-size="13" font-weight="600">{{ legendLines[0] }}</text>
                            <text v-if="legendLines[1]" x="56" y="361" fill="#193247" font-size="13" font-weight="600">{{ legendLines[1] }}</text>
                        </g>
                    </svg>

                    <button
                        v-if="canSimulate"
                        type="button"
                        class="wiring-press-overlay"
                        aria-label="Taster in der Zeichnung"
                        title="im Bild drücken und halten"
                        :aria-pressed="isPressed"
                        :style="pressOverlayStyle"
                        @pointerdown="handleOverlayPointerDown"
                        @pointerup="handleOverlayPointerRelease"
                        @pointercancel="handleOverlayPointerRelease"
                        @lostpointercapture="handleOverlayLostCapture"
                        @keydown="handleOverlayKeyDown"
                        @keyup="handleOverlayKeyUp"
                        @blur="handleOverlayBlur"
                        @click="handleOverlayClick"
                    ></button>
                </div>
                <figcaption class="wiring-caption">{{ diagramCaption }}</figcaption>
            </figure>

            <section
                v-if="isExtension && !isExtensionTest && !isDetailMode"
                class="wiring-extension"
                :aria-labelledby="extensionTitleId"
            >
                <h3 :id="extensionTitleId" class="wiring-extension-title">Neue Verbindungen für die rote LED</h3>
                <ol class="wiring-extension-grid" role="list">
                    <li v-for="card in extensionCards" :key="card.key" class="wiring-extension-card">
                        <div class="wiring-extension-card-head">
                            <span class="wiring-extension-number">{{ card.number }}</span>
                            <h4>{{ card.title }}</h4>
                        </div>
                        <p class="wiring-extension-contacts" :class="`wiring-endpoint-item--${card.tone}`">
                            <span class="wiring-swatch" aria-hidden="true"></span>
                            <strong>{{ card.endpoints }}</strong>
                        </p>
                        <p class="wiring-extension-text"><strong>So steckst du:</strong> {{ card.how }}</p>
                        <p class="wiring-extension-text"><strong>Warum:</strong> {{ card.why }}</p>
                        <div v-if="card.example" class="wiring-extension-example wiring-extension-text">
                            <p><strong>Rechenbeispiel: LED an</strong></p>
                            <p>{{ card.example.assumption }}</p>
                            <p>Spannung am Widerstand: <strong>{{ card.example.voltage }}</strong></p>
                            <p>Strom nach dem Ohmschen Gesetz: <strong>{{ card.example.current }}</strong></p>
                        </div>
                    </li>
                </ol>
            </section>

            <div v-if="!isDetailMode && (!isExtension || isExtensionTest)" class="wiring-under">
                <div v-if="!isExtension" class="wiring-details-grid">
                    <div
                        :id="currentGuideId"
                        ref="currentGuide"
                        class="wiring-current"
                        tabindex="-1"
                        aria-live="polite"
                        aria-atomic="true"
                    >
                        <p class="wiring-status">{{ stepStatus }}</p>
                        <h3>{{ activeInstruction.title }}</h3>
                        <p v-if="!activeInstruction.checklist" class="wiring-contacts">{{ activeInstruction.contacts }}</p>
                        <ul v-if="activeInstruction.checklist" class="wiring-checklist">
                            <li
                                v-for="item in activeInstruction.checklist"
                                :key="item.strong"
                                :class="{ 'wiring-checklist-usb': item.usb }"
                            ><strong>{{ item.strong }}</strong> · {{ item.text }}</li>
                        </ul>
                        <p v-else>{{ activeInstruction.text }}</p>
                        <p v-if="activeInstruction.note" class="wiring-note">{{ activeInstruction.note }}</p>
                    </div>

                    <div class="wiring-endpoints">
                        <p class="wiring-endpoints-title">Verbindungen dieser Stufe</p>
                        <ul v-if="activeConnections.length" class="wiring-endpoint-list">
                            <li
                                v-for="connection in activeConnections"
                                :key="connection.key"
                                class="wiring-endpoint-item"
                                :class="`wiring-endpoint-item--${connection.tone}`"
                                :data-connection="connection.key"
                            >
                                <span class="wiring-swatch" aria-hidden="true"></span>
                                <span><strong>{{ connection.endpoints }}</strong> · {{ connection.description }}</span>
                            </li>
                        </ul>
                        <p v-else class="wiring-endpoint-empty">Noch kein Jumper eingesteckt.</p>
                        <p class="wiring-usb-state">{{ usbStatusText }}</p>
                        <p v-if="activeStep >= 2" class="wiring-pair-hint">
                            Spalte 32 = Paar 1 (E32/F32) · Spalte 34 = Paar 2 (E34/F34)
                        </p>
                        <p v-if="activeStep >= 3" class="wiring-pair-hint">
                            Spalte 29 oben (5) und unten (7) sind durch den Mittelgraben getrennt · Spalte 20 (GP15) bleibt frei
                        </p>
                    </div>
                </div>

                <div v-if="canSimulate" class="wiring-sim">
                    <p class="wiring-sim-title">Optional: Taster im Aufbau simulieren</p>
                    <p class="wiring-sim-preview">
                        Nur Vorschau am Bildschirm – kein Zugriff auf die echte Hardware. Tipp: im Bild drücken und halten
                        (Maus, Touch oder Leertaste/Enter). Beim Verlassen des Schritts wird die Vorschau zurückgesetzt.
                    </p>
                    <div class="wiring-sim-controls" role="group" aria-label="Simulation des Momenttasters">
                        <button
                            type="button"
                            class="wiring-sim-button"
                            :aria-pressed="!isPressed"
                            @click="isPressed = false"
                        >Losgelassen</button>
                        <button
                            type="button"
                            class="wiring-sim-button"
                            :aria-pressed="isPressed"
                            @click="isPressed = true"
                        >Gedrückt</button>
                    </div>
                    <div class="wiring-sim-status" role="status" aria-atomic="true">
                        <p class="wiring-sim-readout">
                            GP13 = {{ isPressed ? '0 (LOW)' : '1 (HIGH)' }} · Board-LED: {{ isPressed ? 'an (grün)' : 'aus' }}
                            <template v-if="isExtensionTest"> · Rote LED: {{ isPressed ? 'an' : 'aus' }}</template>
                        </p>
                        <p v-if="isExtensionTest">{{ isPressed
                            ? 'GP13 liegt auf LOW (0). Das Programm schaltet die eingebaute LED und die rote LED an GP15 ein.'
                            : 'GP13 liegt auf HIGH (1). Nach dem Loslassen sind beide LEDs aus.' }}</p>
                        <p v-else>{{ isPressed
                            ? 'Gedrückt verbindet der Taster beide Paare mit GND: GP13 liegt über den Serienwiderstand 7–8 auf LOW (0). Der kleine Strom des Pull-ups fließt über 5–6 und den Taster nach GND. Das Programm schaltet die eingebaute LED ein.'
                            : 'Losgelassen sind die Paare getrennt. Der externe Pull-up 5–6 (10 kΩ) hält GP13 auf HIGH (1) – durch den Serienwiderstand 7–8 fließt dabei kein nennenswerter Strom. Die eingebaute LED bleibt aus.' }}</p>
                    </div>
                </div>

                <div v-if="!isExtension" class="wiring-actions">
                    <button type="button" class="wiring-primary" @click="handlePrimaryAction">
                        {{ activeStep === lastStep ? 'Aufbau neu starten' : 'Nächster Aufbauschritt' }}
                    </button>
                    <button
                        v-if="isPreparation"
                        type="button"
                        class="wiring-quick"
                        @click="showFinishedWiring"
                    >Fertigen Aufbau ansehen</button>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'

const props = defineProps({
    step: {
        type: Number,
        default: null,
    },
    mode: {
        type: String,
        default: 'steps',
    },
})
const emit = defineEmits(['update:step'])
const isExtensionTest = computed(() => props.mode === 'extension-test')
const isButtonDetail = computed(() => props.mode === 'button-detail')
const isLedDetail = computed(() => props.mode === 'led-detail')
const isDetailMode = computed(() => isButtonDetail.value || isLedDetail.value)
const isExtension = computed(() => props.mode === 'extension' || isExtensionTest.value || isLedDetail.value)

const steps = [
    {
        number: 0,
        title: 'Pico 2 bereitlegen',
        contacts: 'Noch nichts eingesteckt · USB abgezogen',
        text: 'Lege den Pico 2 mit Stiftleisten neben das Steckbrett. Drehe ihn so, dass die USB-Buchse nach links zeigt. Die eingebaute LED sitzt bereits auf der Platine, links neben der USB-Buchse unterhalb der Längsmitte.',
        note: 'Steck zuerst alles ohne Strom ein. Du kannst Schritt für Schritt vorgehen oder dir zuerst den fertigen Aufbau ansehen.',
        diagram: 'Das Breadboard ist leer, kein Bauteil und kein Jumper ist eingesteckt. Der Pico 2 mit dunkelgrüner Platine, 20 goldenen Pads pro Reihe und eingebauter LED liegt getrennt unter dem Breadboard bereit, die silberne USB-Buchse zeigt nach links, das USB-Kabel ist abgezogen.',
        caption: 'Leeres Breadboard mit 36 Spalten. Der Pico 2 liegt getrennt bereit und die USB-Buchse zeigt nach links. Die +/−-Leisten bleiben frei.',
        strips: [],
        legend: [],
    },
    {
        number: 1,
        title: 'Pico 2 einsetzen',
        contacts: 'C1–C20 und H1–H20 · USB links',
        text: 'Stecke den Pico 2 längs über den Mittelgraben. GP13 (physischer Pin 17) steckt in H17, GND (physischer Pin 18) in H18. Das USB-Kabel bleibt abgezogen.',
        note: '3V3 (OUT, physischer Pin 36) steckt in C5 und wird ab Schritt 4 über B5 im selben oberen Kontaktstreifen A5–E5 abgegriffen. GP15 (Pin 20 in H20) bleibt frei.',
        diagram: 'Der Pico 2 steckt längs mit silberner USB-Buchse links in C1 bis C20 und H1 bis H20. GP13 mit physischer Pin-Nummer 17 sitzt in H17, GND mit physischer Pin-Nummer 18 in H18 und 3V3 mit physischer Pin-Nummer 36 in C5; die Kontaktstreifen F17 bis J17 und F18 bis J18 sind markiert. Taster, Widerstände und Jumper fehlen noch, GP15 bleibt frei und das USB-Kabel ist abgezogen.',
        caption: 'Verbunden sind jeweils nur die fünf Löcher A bis E oder F bis J einer nummerierten Spalte. Der Mittelgraben trennt beide Seiten; die +/−-Leisten bleiben frei.',
        strips: [
            { number: 17, half: 'F-J', tone: 'signal' },
            { number: 18, half: 'F-J', tone: 'ground' },
        ],
        legend: ['GP13 = Pin 17 = H17 · GND = Pin 18 = H18', '3V3 = Pin 36 = C5 (später über B5) · GP15 frei · USB abgezogen'],
    },
    {
        number: 2,
        title: 'Taster einsetzen',
        contacts: 'Beispiel: E32/F32 und E34/F34',
        text: 'Setze den Taster über den Mittelgraben. Die Beine eines festen Kontaktpaars stecken links in Spalte 32, die des anderen rechts in Spalte 34.',
        note: 'Die Abstände können abweichen. Prüfe die Paare ohne Strom mit dem Durchgangsprüfer und passe die Spalten an deinen Taster an. Verwende für GP13 und GND zwei verschiedene Paare.',
        diagram: 'Der vierbeinige Momenttaster sitzt über dem Mittelgraben. Im Beispiel liegen die vier Beine in E32, F32, E34 und F34. Zwei senkrechte Paare stehen links in Spalte 32 zwischen E32 und F32 und rechts in Spalte 34 zwischen E34 und F34. Die Spalten 32 und 34 sind getrennt, die beiden Paare sind im losgelassenen Zustand nicht verbunden. Die Jumper und Widerstände fehlen noch und USB ist abgezogen.',
        caption: 'Markiert sind die Gruppen F32–J32 und F34–J34. Über die festen Taster-Paare gehört zusätzlich A32–E32 zu Paar 1 und A34–E34 zu Paar 2; der Mittelgraben selbst verbindet nichts.',
        strips: [
            { number: 32, half: 'F-J', tone: 'signal' },
            { number: 34, half: 'F-J', tone: 'ground' },
        ],
        legend: ['Paar 1: E32/F32 · Paar 2: E34/F34', 'Senkrechte Paare in Spalte 32 und 34 · getrennt'],
    },
    {
        number: 3,
        title: 'GP13 + Serienwiderstand',
        contacts: 'Petrol: I17 → I29 · Serienwiderstand 7–8 (10 kΩ): J29 → J32',
        text: 'Stecke den grünen (petrolfarbenen) Jumper von I17 nach I29 und den ersten 10-kΩ-Widerstand als Serienwiderstand 7–8 von J29 nach J32. H17 (GP13) und I17 liegen im selben Kontaktstreifen F17–J17, I29 und J29 im unteren Streifen F29–J29. J32 liegt im selben Streifen F32–J32 wie F32, also an Paar 1 des Tasters.',
        note: 'GP13 ist damit über den Serienwiderstand 7–8 an Paar 1 angeschlossen, nicht direkt mit einem Jumper am Taster. Als Eingang zieht GP13 fast keinen Strom, daher fällt an 7–8 kaum Spannung ab. Stecke nicht in Spalte 20: Dort läge mit H20 der Pin GP15 am Kabel. USB bleibt abgezogen.',
        diagram: 'Der petrolfarbene Jumper steckt mit runden Steckenden auf I17 und I29 und verbindet die Streifen F17–J17 mit GP13 in H17 und F29–J29. Der Serienwiderstand 7–8 mit 10 kΩ und fünf Farbringen sitzt waagrecht von J29 nach J32: J29 liegt mit I29 in F29–J29, J32 liegt mit F32 in F32–J32 am Bein F32 von Paar 1. Der Mittelgraben trennt die obere und untere Hälfte von Spalte 29. Roter Jumper, Pull-up und schwarzer GND-Jumper fehlen noch, Spalte 20 bleibt frei und USB ist abgezogen.',
        caption: 'GP13 (H17) führt über den Petrol-Jumper I17 → I29 und den Serienwiderstand 7–8 (J29 → J32) an F32 (Paar 1). Der Mittelgraben trennt Spalte 29 oben und unten.',
        strips: [
            { number: 17, half: 'F-J', tone: 'signal' },
            { number: 29, half: 'F-J', tone: 'signal' },
            { number: 32, half: 'F-J', tone: 'signal' },
        ],
        legend: ['I17→I29 (petrol) · J29→J32 (Serien-R 7–8, 10 kΩ)', 'GP13 über 7–8 an Paar 1 · USB abgezogen'],
    },
    {
        number: 4,
        title: 'Rote Leitung + Pull-up',
        contacts: 'Rot (3,3 V): B5 → B29 · Pull-up 5–6 (10 kΩ): D29 → D32',
        text: 'Verbinde B5 mit B29 mit dem roten Jumper: B5 liegt mit C5 (3V3, Pin 36) im selben oberen Kontaktstreifen A5–E5. Stecke den zweiten 10-kΩ-Widerstand als Pull-up 5–6 von D29 nach D32. D29 liegt mit B29 in A29–E29 (Punkt 5), D32 liegt mit E32 in A32–E32 (Punkt 6). Über das feste Tasterpaar E32/F32 und den Streifen F32–J32 sind damit 6, 1, 3 und 8 miteinander verbunden.',
        note: 'Der externe Pull-up 5–6 hält GP13 beim Loslassen offen auf HIGH (1). Dabei fließt durch den Serienwiderstand 7–8 und den GP13-Eingang kein nennenswerter Strom, sodass dort fast die vollen 3,3 V anliegen. Schwarz (GND) fehlt noch, USB bleibt abgezogen.',
        diagram: 'Oben liegt der rote 3,3-V-Jumper klar sichtbar von B5 nach B29: B5 liegt mit 3V3 (C5, Pin 36) in A5–E5, B29 mit D29 in A29–E29. Der Pull-up 5–6 mit 10 kΩ und Farbringen steckt von D29 nach D32 und verbindet so 5 mit 6 (D32 mit E32 in A32–E32). Der Petrol-Jumper I17 nach I29 und der Serienwiderstand 7–8 von J29 nach J32 aus Schritt 3 bleiben stecken. Der schwarze GND-Jumper fehlt noch, USB ist abgezogen und eine externe LED ist nicht vorhanden.',
        caption: 'Rote 3,3-V-Leitung B5 → B29 und Pull-up 5–6 (10 kΩ) D29 → D32 ergänzen Schritt 3. Im Betrieb hält der Pull-up GP13 beim Loslassen auf HIGH. GND fehlt noch, USB ist abgezogen.',
        strips: [
            { number: 5, half: 'A-E', tone: 'power' },
            { number: 29, half: 'A-E', tone: 'power' },
            { number: 32, half: 'A-E', tone: 'signal' },
            { number: 17, half: 'F-J', tone: 'signal' },
            { number: 29, half: 'F-J', tone: 'signal' },
            { number: 32, half: 'F-J', tone: 'signal' },
        ],
        legend: ['B5→B29 (rot) · I17→I29 (petrol) · D29→D32 (5–6) · J29→J32 (7–8)', '2 × 10 kΩ · GND (schwarz) fehlt noch · USB abgezogen'],
    },
    {
        number: 5,
        title: 'GND und Kontrolle',
        contacts: 'Schwarz (GND): J18 → J34',
        text: 'Stromlose Kontrolle des fertigen Aufbaus bei abgezogenem USB.',
        checklist: [
            { strong: 'Schwarz: J18 → J34', text: 'Kabel unter den anderen Kabeln entlangführen.' },
            { strong: 'Verbindungen prüfen', text: 'Drei Jumper und beide 10-kΩ-Widerstände mit der Verbindungsliste daneben vergleichen.' },
            { strong: 'USB abgezogen lassen', text: 'Erst zum Test wieder einstecken.', usb: true },
        ],
        diagram: 'Vollständiger Aufbau ohne USB: Pico 2 in C1 bis C20 und H1 bis H20, Taster in E32, F32, E34 und F34. Der rote Jumper steckt oben auf B5 und B29, der Pull-up 5–6 mit 10 kΩ auf D29 und D32, der petrolfarbene Jumper auf I17 und I29, der Serienwiderstand 7–8 mit 10 kΩ auf J29 und J32 und der dunkle GND-Jumper getrennt darunter auf J18 und J34. Die drei Jumper und zwei Widerstände sind mit ihren Endpunkten beschriftet. Keine externe LED ist vorhanden. Das USB-Kabel ist abgezogen.',
        caption: 'Stromlose Kontrolle des vollständigen Aufbaus bei abgezogenem USB. Alle drei Jumper und beide 10-kΩ-Widerstände stehen mit ihren Endpunkten in der Verbindungsliste daneben.',
        strips: [
            { number: 5, half: 'A-E', tone: 'power' },
            { number: 29, half: 'A-E', tone: 'power' },
            { number: 32, half: 'A-E', tone: 'signal' },
            { number: 17, half: 'F-J', tone: 'signal' },
            { number: 29, half: 'F-J', tone: 'signal' },
            { number: 32, half: 'F-J', tone: 'signal' },
            { number: 18, half: 'F-J', tone: 'ground' },
            { number: 34, half: 'F-J', tone: 'ground' },
        ],
        legend: ['B5→B29 (rot) · I17→I29 (petrol) · J18→J34 (schwarz)', '10 kΩ: D29→D32 (5–6) · J29→J32 (7–8) · USB abgezogen'],
    },
    {
        number: 6,
        title: 'LED testen',
        contacts: 'USB-Datenkabel links einstecken · Aufbau aus Schritt 5 bleibt unverändert',
        text: 'Nach der stromlosen Kontrolle aus Schritt 5 steckst du das USB-Datenkabel links an der USB-Buchse ein. Unter „Programmierung“ findest du den Code für Thonny. Starte ihn und drücke dann den echten Taster: Die eingebaute LED geht an. Beim Loslassen geht sie wieder aus.',
        note: 'Die Schaltflächen hier und das Drücken direkt auf dem gezeichneten Taster sind nur eine Vorschau ohne Zugriff auf echte Hardware. Beim Verlassen des Schritts wird die Vorschau zurückgesetzt.',
        diagram: 'Fertiger Aufbau mit Pico 2 in C1 bis C20 und H1 bis H20, Taster in E32, F32, E34 und F34, rotem Jumper B5 nach B29, Pull-up 10 kΩ von D29 nach D32, petrolfarbenem Jumper I17 nach I29, Serienwiderstand 10 kΩ von J29 nach J32 und schwarzem GND-Jumper J18 nach J34. Das USB-Datenkabel ist links in die silberne USB-Buchse eingesteckt. Die eingebaute LED sitzt links auf der Platine neben der USB-Buchse. Eine externe LED ist nicht vorhanden.',
        caption: 'Nach der Kontrolle: USB-Datenkabel links eingesteckt und Code in Thonny gestartet. Gedrückt schließt der Taster nach GND – GP13 geht über 7–8 auf 0 (LOW) und die eingebaute LED leuchtet.',
        strips: [
            { number: 5, half: 'A-E', tone: 'power' },
            { number: 29, half: 'A-E', tone: 'power' },
            { number: 32, half: 'A-E', tone: 'signal' },
            { number: 17, half: 'F-J', tone: 'signal' },
            { number: 29, half: 'F-J', tone: 'signal' },
            { number: 32, half: 'F-J', tone: 'signal' },
            { number: 18, half: 'F-J', tone: 'ground' },
            { number: 34, half: 'F-J', tone: 'ground' },
        ],
        legend: ['B5→B29 (rot) · I17→I29 (petrol) · J18→J34 (schwarz) · R: D29→D32, J29→J32', ''],
    },
]

const lastStep = steps.length - 1
const columns = Array.from({ length: 36 }, (_, index) => ({ number: index + 1, x: 70 + 19 * index }))
const extendedColumns = Array.from({ length: 41 }, (_, index) => ({ number: index + 1, x: 70 + 19 * index }))
const boardColumns = computed(() => isExtension.value ? extendedColumns : columns)
const railRightX = computed(() => isExtension.value ? 833 : 738)
const railLabelX = computed(() => isExtension.value ? 852 : 757)
const baseLabelledColumnNumbers = [1, 5, 10, 15, 17, 18, 20, 29, 32, 34, 36]
const labelledColumns = computed(() => {
    const numbers = isExtension.value ? [...baseLabelledColumnNumbers, 35, 40, 41] : baseLabelledColumnNumbers
    return boardColumns.value.filter(column => numbers.includes(column.number))
})
const picoColumns = columns.slice(0, 20)
const rows = [
    { label: 'A', y: 78 },
    { label: 'B', y: 95 },
    { label: 'C', y: 112 },
    { label: 'D', y: 129 },
    { label: 'E', y: 146 },
    { label: 'F', y: 192 },
    { label: 'G', y: 209 },
    { label: 'H', y: 226 },
    { label: 'I', y: 246 },
    { label: 'J', y: 274 },
]
const buttonLegs = [
    { key: 'E32', x: 659, y: 146 },
    { key: 'F32', x: 659, y: 192 },
    { key: 'E34', x: 697, y: 146 },
    { key: 'F34', x: 697, y: 192 },
]
const wiringConnections = [
    {
        key: 'gp13',
        tone: 'signal',
        endpoints: 'I17 → I29',
        description: 'GP13 (Petrol/Grün): Streifen F17–J17 zum Streifen F29–J29',
        minStep: 3,
    },
    {
        key: 'series',
        tone: 'resistor',
        endpoints: 'J29 → J32',
        description: 'Serienwiderstand 7–8 (10 kΩ): von 7 (mit I29) zu 8 (mit F32)',
        minStep: 3,
    },
    {
        key: 'power',
        tone: 'power',
        endpoints: 'B5 → B29',
        description: 'Rote 3,3-V-Leitung: B5 (Streifen von C5/3V3) zu 5 in B29/D29',
        minStep: 4,
    },
    {
        key: 'pullup',
        tone: 'resistor',
        endpoints: 'D29 → D32',
        description: 'Pull-up 5–6 (10 kΩ): von 5 (mit B29) zu 6 (mit E32)',
        minStep: 4,
    },
    {
        key: 'gnd',
        tone: 'ground',
        endpoints: 'J18 → J34',
        description: 'GND (Schwarz): J18 (Streifen von H18) an Paar 2 in J34',
        minStep: 5,
    },
]
const loosePicoPadXs = Array.from({ length: 20 }, (_, index) => 74 + index * 10.4)
// Button housing center in viewBox coordinates (647 + 31, 136 + 33).
const pressOverlayStyle = computed(() => ({
    left: `${(678 / (isExtension.value ? 889 : 794)) * 100}%`,
    top: `${(169 / 378) * 100}%`,
    minWidth: '44px',
    minHeight: '44px',
    transform: 'translate(-50%, -50%)',
}))

const extensionCaption = 'Die rote LED sitzt rechts: Anode in D40, Kathode in D41.'
const extensionCards = [
    {
        number: 1,
        key: 'gp15-jumper',
        tone: 'signal',
        title: 'Signal-Jumper',
        endpoints: 'I20 → E35',
        how: 'Stecke den petrolfarbenen Jumper von I20 nach E35. I20 liegt im Fünferstreifen F20–J20 zusammen mit H20 (GP15, Pin 20).',
        why: 'GP15 gibt das digitale Signal für die rote LED aus: HIGH schaltet sie ein, LOW schaltet sie aus.',
    },
    {
        number: 2,
        key: 'led-resistor',
        tone: 'resistor',
        title: '330-Ω-Vorwiderstand',
        endpoints: 'A35 → A40',
        how: 'Stecke den 330-Ω-Widerstand von A35 nach A40. A35 ist über denselben Fünferstreifen A35–E35 mit E35 verbunden. A40 leitet zur Anode in D40.',
        why: 'Widerstand und LED liegen in Reihe. Durch beide fließt derselbe Strom. Ohne Widerstand könnte er zu groß werden. Die 330 Ω schützen so die LED und GP15.',
        example: {
            assumption: 'Bei HIGH liefert GP15 etwa 3,3 V. Für die rote LED nehmen wir 2,0 V an. Die restliche Spannung fällt am Widerstand ab.',
            voltage: '3,3 V − 2,0 V = 1,3 V',
            current: 'I = U / R = 1,3 V / 330 Ω ≈ 4 mA',
        },
    },
    {
        number: 3,
        key: 'red-led',
        tone: 'power',
        title: 'Rote LED',
        endpoints: 'D40 (+, lang) / D41 (−, kurz)',
        how: 'Stecke das lange Bein (Anode, +) in D40 und das kurze Bein (Kathode, −) in D41. Die Beine stecken in getrennten Fünferstreifen A40–E40 und A41–E41.',
        why: 'Wegen ihrer Polung leuchtet die LED umgedreht nicht. D40 führt zum Vorwiderstand, D41 zum GND-Jumper.',
    },
    {
        number: 4,
        key: 'led-gnd',
        tone: 'ground',
        title: 'GND-Jumper',
        endpoints: 'E41 → H34',
        how: 'Stecke den dunklen Jumper von E41 nach H34. E41 teilt den Fünferstreifen A41–E41 mit D41, H34 liegt mit J34 im Streifen F34–J34.',
        why: 'H34 liegt über J34 → J18 an GND. Damit schließt sich der Stromkreis – ohne Rückweg bleibt die LED aus. Prüfe alle Steckplätze und stecke USB erst nach der Kontrolle wieder ein.',
    },
]
const extensionStrips = [
    ...steps[5].strips,
    { number: 20, half: 'F-J', tone: 'signal' },
    { number: 35, half: 'A-E', tone: 'signal' },
    { number: 40, half: 'A-E', tone: 'signal' },
    { number: 41, half: 'A-E', tone: 'ground' },
]
const extensionLegendLines = [
    'Neu: I20→E35 (GP15) · 330 Ω: A35→A40 · rote LED: D40 (+, lang) / D41 (−, kurz)',
    'Neu: GND E41→H34 (Streifen von J34) · USB abgezogen',
]
const extensionDiagramDetails = [
    'Auf dem Pico 2 ist GP15 mit Pin 20 und H20 beschriftet und umrandet. ',
    'Der petrolfarbene Signal-Jumper steckt von I20 im Streifen F20–J20 (mit GP15) nach E35 im oberen Streifen A35–E35. ',
    'Der Vorwiderstand 330 Ω steckt waagrecht von A35 (ebenfalls in A35–E35) nach A40 im eigenen Streifen A40–E40. ',
    'Rechts hat die rote LED ihr langes Bein (Anode, Plus) in D40 im selben Streifen A40–E40 hinter dem Widerstand ',
    'und ihr kurzes Bein (Kathode, Minus) in D41 im getrennten Streifen A41–E41. ',
    'Der dunkle GND-Jumper führt von E41 (Streifen A41–E41 mit der Kathode) nach H34 im Streifen F34–J34, ',
    'der über J34 und das unveränderte schwarze Kabel von J18 nach J34 mit GND (H18, Pin 18) verbunden ist. ',
    'Die Kärtchen Paar 1 und Paar 2 sind ausgeblendet, damit der neue Zweig rechts frei liegt.',
].join('')

const detailViews = {
    'button-detail': {
        viewBox: '550 75 224 224',
        aspectRatio: '224 / 224',
        ariaLabel: 'Nahaufnahme des fertigen Tasteraufbaus ohne USB: Taster in Paar 1 (E32/F32) und Paar 2 (E34/F34) mit beiden 10-kΩ-Widerständen D29 → D32 und J29 → J32.',
        caption: 'Taster in Paar 1 (E32/F32) und Paar 2 (E34/F34) mit beiden 10-kΩ-Widerständen D29 → D32 und J29 → J32 · USB abgezogen.',
    },
    'led-detail': {
        viewBox: '687 58 176 193',
        aspectRatio: '176 / 193',
        ariaLabel: 'Nahaufnahme der roten LED ohne USB: 330-Ω-Widerstand A35 → A40, rote LED mit Plus in D40 und Minus in D41 sowie GND-Jumper E41 → H34.',
        caption: '330-Ω-Widerstand A35 → A40 · rote LED: Plus (+) in D40, Minus (−) in D41 · GND-Jumper E41 → H34.',
    },
}
const detailView = computed(() => detailViews[props.mode] ?? null)

const currentGuideId = `button-led-wiring-current-${useId()}`
const extensionTitleId = `button-led-extension-title-${useId()}`
const currentGuide = ref(null)
const activeStep = ref(isExtension.value || isDetailMode.value ? 5 : isStep(props.step) ? props.step : 0)
const isPressed = ref(false)
let overlayPointerActive = false
let overlayKeyActive = false

const isPreparation = computed(() => activeStep.value === 0)
const canSimulate = computed(() => !isDetailMode.value && (isExtensionTest.value || (!isExtension.value && activeStep.value === lastStep)))
const isUsbConnected = canSimulate
const activeInstruction = computed(() => steps[activeStep.value])
const stepStatus = computed(() => isPreparation.value ? 'Vorbereitung' : `Schritt ${activeStep.value} von ${lastStep}`)
const isSimulationClosed = computed(() => canSimulate.value && isPressed.value)
const extensionTestState = computed(() => isPressed.value
    ? 'Gedrückt: GP13 = 0 (LOW) · Beide LEDs an'
    : 'Losgelassen: GP13 = 1 (HIGH) · Beide LEDs aus')
const diagramViewBox = computed(() => detailView.value
    ? detailView.value.viewBox
    : isExtension.value ? '0 0 889 378' : '0 0 794 378')
const diagramStyle = computed(() => detailView.value
    ? { aspectRatio: detailView.value.aspectRatio }
    : isExtension.value ? { aspectRatio: '889 / 378' } : undefined)
const diagramCaption = computed(() => {
    if (detailView.value) {
        return detailView.value.caption
    }
    if (isExtensionTest.value) {
        return 'USB ist in der Vorschau eingesteckt. Drück den Taster, um beide LEDs zu testen.'
    }

    return isExtension.value ? extensionCaption : activeInstruction.value.caption
})
const activeConnections = computed(() => wiringConnections.filter(connection => activeStep.value >= connection.minStep))
const usbStatusText = computed(() => isUsbConnected.value
    ? 'USB: Datenkabel links eingesteckt'
    : 'USB: abgezogen (stromlos)')
const highlightedStrips = computed(() => {
    const strips = isExtension.value ? extensionStrips : activeInstruction.value.strips

    return strips.map(strip => {
        const column = boardColumns.value[strip.number - 1]
        const yStart = strip.half === 'A-E' ? 78 : 192
        const yEnd = strip.half === 'A-E' ? 146 : 274

        return {
            key: `${strip.half}-${strip.number}`,
            path: `M${column.x} ${yStart}V${yEnd}`,
            tone: strip.tone,
        }
    })
})
const legendLines = computed(() => {
    if (isExtensionTest.value) {
        return [extensionLegendLines[0], extensionTestState.value]
    }
    if (isExtension.value) {
        return extensionLegendLines
    }
    if (activeStep.value !== lastStep) {
        return activeInstruction.value.legend
    }

    return [
        activeInstruction.value.legend[0],
        isPressed.value
            ? 'Gedrückt: GP13 = 0 (LOW) · Board-LED an (grün)'
            : 'Losgelassen: GP13 = 1 (HIGH) · Board-LED aus',
    ]
})
const simulationDiagramDescription = computed(() => isPressed.value
    ? 'Simulation (nur Vorschau) im gedrückten Zustand: Der Schalter zwischen Paar 1 und Paar 2 ist geschlossen und verbindet den Eingang über den Serienwiderstand 7–8 mit GND, GP13 = 0 (LOW), die Board-LED leuchtet sichtbar grün.'
    : 'Simulation (nur Vorschau) im losgelassenen Zustand: Der Schalter zwischen Paar 1 und Paar 2 ist offen, der externe Pull-up 5–6 hält den Eingang, GP13 = 1 (HIGH), die Board-LED ist aus.')
const diagramAriaLabel = computed(() => {
    if (detailView.value) {
        return detailView.value.ariaLabel
    }
    if (isExtensionTest.value) {
        return `Steckbild der roten LED an GP15 mit eingestecktem USB. ${extensionDiagramDetails} Simulation: ${extensionTestState.value}.`
    }
    if (isExtension.value) {
        return `Steckbild der roten LED an GP15 bei abgezogenem USB. ${extensionDiagramDetails}`
    }

    const baseLabel = `Breadboard-Draufsicht, ${stepStatus.value}: ${activeInstruction.value.diagram}`
    return activeStep.value === lastStep ? `${baseLabel} ${simulationDiagramDescription.value}` : baseLabel
})

watch(() => props.step, (step) => {
    if (!isExtension.value && !isDetailMode.value && isStep(step) && step !== activeStep.value) {
        activeStep.value = step
    }
})

watch([activeStep, canSimulate], () => {
    isPressed.value = false
    overlayPointerActive = false
    overlayKeyActive = false
}, { flush: 'sync' })

function columnTone(number) {
    if (isExtension.value) {
        if (number === 20 || number === 35 || number === 40) {
            return 'signal'
        }
        if (number === 41) {
            return 'ground'
        }
    }
    if (number === 5) {
        return activeStep.value >= 4 ? 'power' : null
    }
    if (number === 17 || number === 32) {
        return activeStep.value >= 3 ? 'signal' : null
    }
    if (number === 18 || number === 34) {
        return activeStep.value >= 5 ? 'ground' : null
    }
    return null
}

function columnLabelColor(number) {
    const tone = columnTone(number)
    if (tone === 'signal') return '#006b70'
    if (tone === 'power') return '#b32b2b'
    return '#193247'
}

function isStep(step) {
    return Number.isInteger(step) && step >= 0 && step <= lastStep
}

function selectStep(step) {
    if (isExtension.value || isDetailMode.value || !isStep(step) || step === activeStep.value) return

    activeStep.value = step
    emit('update:step', step)
}

function handlePrimaryAction() {
    selectStep(activeStep.value === lastStep ? 0 : activeStep.value + 1)
}

function showFinishedWiring() {
    selectStep(5)
    currentGuide.value?.focus()
}

function jumpToCurrentGuide(event) {
    event.preventDefault()
    currentGuide.value?.focus()
}

function captureOverlayPointer(event) {
    const target = event.currentTarget
    if (!target || typeof target.setPointerCapture !== 'function' || event.pointerId === undefined) return

    try {
        target.setPointerCapture(event.pointerId)
    } catch {
        // Synthetic test events may not correspond to an active browser pointer.
    }
}

function releaseOverlayPointerCapture(target, pointerId) {
    if (!target || pointerId === undefined || typeof target.releasePointerCapture !== 'function') return

    try {
        if (typeof target.hasPointerCapture !== 'function' || target.hasPointerCapture(pointerId)) {
            target.releasePointerCapture(pointerId)
        }
    } catch {
        // Pointer capture was already released by the browser.
    }
}

function handleOverlayPointerDown(event) {
    if (event.button !== 0 || overlayPointerActive) return

    overlayPointerActive = true
    captureOverlayPointer(event)
    isPressed.value = true
}

function handleOverlayPointerRelease(event) {
    overlayPointerActive = false
    releaseOverlayPointerCapture(event.currentTarget, event.pointerId)
    isPressed.value = false
}

function handleOverlayLostCapture() {
    overlayPointerActive = false
    isPressed.value = false
}

function isActivationKey(key) {
    return key === ' ' || key === 'Enter'
}

function handleOverlayKeyDown(event) {
    if (!isActivationKey(event.key)) return

    event.preventDefault()
    overlayKeyActive = true
    if (!event.repeat) {
        isPressed.value = true
    }
}

function handleOverlayKeyUp(event) {
    if (!isActivationKey(event.key)) return

    event.preventDefault()
    overlayKeyActive = false
    isPressed.value = false
}

function handleOverlayBlur() {
    overlayPointerActive = false
    overlayKeyActive = false
    isPressed.value = false
}

function handleOverlayClick(event) {
    // Real mouse/touch clicks (detail > 0) are already handled by pointerdown/pointerup.
    // Keyboard activation uses keydown/keyup above; detail === 0 serves assistive tech clicks.
    if (event.detail !== 0 || overlayKeyActive || overlayPointerActive) return

    isPressed.value = !isPressed.value
}
</script>

<style scoped>
.button-led-wiring-guide {
    container: button-led-wiring / inline-size;
    min-width: 0;
    color: var(--ink, #193247);
    font-family: 'Segoe UI', sans-serif;
    font-size: var(--body-size, 1.0625rem);
    line-height: 1.5;
}
.wiring-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 14px;
    min-width: 0;
}
.wiring-steps {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.wiring-steps li {
    min-width: 0;
}
.wiring-board {
    min-width: 0;
    margin: 0;
    padding: clamp(6px, 1.2vw, 12px);
    border: 1px solid var(--line, #cddbe4);
    border-radius: 12px;
    background: #ffffff;
}
.wiring-drawing-stage {
    position: relative;
}
.wiring-board__drawing {
    display: block;
    width: 100%;
    height: auto;
    aspect-ratio: 794 / 378;
    font-family: 'Segoe UI', sans-serif;
}
.strip-highlight--signal {
    stroke: #006b70;
}
.strip-highlight--ground {
    stroke: #475569;
}
.strip-highlight--power {
    stroke: #cb3d3c;
}
.wiring-caption {
    margin: 8px 0 2px;
    color: var(--muted, #4a6374);
    font-size: var(--note-size, 1rem);
    line-height: 1.45;
}
.wiring-extension {
    min-width: 0;
}
.wiring-extension-title {
    margin: 0 0 12px;
    color: var(--ink, #193247);
    font-size: 1.15rem;
    font-weight: 740;
    line-height: 1.3;
    letter-spacing: -.01em;
}
.wiring-extension-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 25rem), 1fr));
    gap: 14px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.wiring-extension-card {
    display: grid;
    align-content: start;
    gap: 10px;
    min-width: 0;
    margin: 0;
    padding: 16px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 10px;
    background: #f7fafc;
    color: var(--ink, #193247);
}
.wiring-extension-card-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    min-width: 0;
}
.wiring-extension-number {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    border-radius: 999px;
    background: var(--active, #e0f3f0);
    color: #155654;
    font-size: var(--note-size, 1rem);
    font-weight: 750;
    line-height: 1;
}
.wiring-extension-card h4 {
    margin: 0;
    color: var(--ink, #193247);
    font-size: 1.0625rem;
    font-weight: 750;
    line-height: 1.3;
}
.wiring-extension-card p {
    margin: 0;
}
.wiring-extension-contacts {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    color: var(--ink, #193247);
    font-size: var(--note-size, 1rem);
    line-height: 1.4;
}
.wiring-extension-contacts .wiring-swatch {
    flex: none;
    transform: none;
}
.wiring-extension-text {
    color: var(--ink, #193247);
    font-size: var(--note-size, 1rem);
    line-height: 1.5;
}
.wiring-extension-example {
    display: grid;
    gap: 5px;
    min-width: 0;
    padding: 10px 12px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 8px;
    background: #fff;
}
.wiring-under {
    display: grid;
    gap: 12px;
    min-width: 0;
}
.wiring-details-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
    align-items: start;
    gap: 12px;
    min-width: 0;
}
.wiring-current,
.wiring-endpoints {
    display: grid;
    gap: 7px;
    min-width: 0;
    padding: 13px 15px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 10px;
    background: #f7fafc;
}
.wiring-current :is(p, h3),
.wiring-endpoints p {
    margin: 0;
}
.wiring-status,
.wiring-endpoints-title {
    color: var(--muted, #4a6374);
    font-size: var(--note-size, 1rem);
    font-weight: 650;
}
.wiring-current h3 {
    font-size: 1.25rem;
    line-height: 1.25;
    font-weight: 750;
}
.wiring-contacts {
    color: #155654;
    font-weight: 750;
}
.wiring-checklist {
    display: grid;
    gap: 6px;
    margin: 0;
    padding-inline-start: 1.15em;
}
.wiring-checklist li {
    line-height: 1.45;
}
.wiring-checklist .wiring-checklist-usb {
    padding: 6px 10px;
    border: 1px solid #bd770c;
    border-radius: 8px;
    background: #fff7e2;
    color: #693b11;
}
.wiring-note,
.wiring-usb-state,
.wiring-pair-hint,
.wiring-endpoint-empty {
    color: var(--muted, #4a6374);
    font-size: var(--note-size, 1rem);
}
.wiring-usb-state {
    font-weight: 700;
    color: var(--ink, #193247);
}
.wiring-endpoint-list {
    display: grid;
    gap: 8px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.wiring-endpoint-item {
    display: grid;
    grid-template-columns: 14px minmax(0, 1fr);
    align-items: baseline;
    gap: 9px;
    font-size: var(--note-size, 1rem);
    line-height: 1.4;
}
.wiring-swatch {
    display: inline-block;
    width: 12px;
    height: 12px;
    border-radius: 3px;
    transform: translateY(1px);
}
.wiring-endpoint-item--signal .wiring-swatch {
    background: #006b70;
}
.wiring-endpoint-item--ground .wiring-swatch {
    background: #193247;
}
.wiring-endpoint-item--power .wiring-swatch {
    background: #cb3d3c;
}
.wiring-endpoint-item--resistor .wiring-swatch {
    background: #cde4e4;
    box-shadow: inset 0 0 0 1px #537573;
}
.button-led-wiring-guide button {
    box-sizing: border-box;
    min-width: 44px;
    min-height: 44px;
    padding: 9px 14px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 8px;
    background: #ffffff;
    color: inherit;
    font-family: inherit;
    font-size: var(--control-size, 1.0625rem);
    font-weight: 650;
    line-height: 1.25;
    cursor: pointer;
}
.button-led-wiring-guide .wiring-press-overlay {
    position: absolute;
    z-index: 2;
    width: 7.808564%;
    height: 17.460317%;
    min-width: 44px;
    min-height: 44px;
    padding: 0;
    transform: translate(-50%, -50%);
    border: 2px solid transparent;
    border-radius: 12px;
    background: transparent;
    touch-action: none;
    -webkit-tap-highlight-color: transparent;
}
.button-led-wiring-guide .wiring-press-overlay[aria-pressed='true'] {
    border-color: rgba(0, 107, 112, .8);
    background: rgba(0, 107, 112, .12);
}
.button-led-wiring-guide button:focus-visible,
.wiring-jump:focus-visible,
.wiring-current:focus-visible {
    outline: 3px solid var(--accent, #006b70);
    outline-offset: 3px;
}
.button-led-wiring-guide .wiring-press-overlay:focus-visible {
    outline: 3px solid var(--accent, #006b70);
    outline-offset: 3px;
    border-color: rgba(0, 107, 112, .5);
    background: rgba(0, 107, 112, .08);
}
.wiring-current:focus {
    outline: 3px solid var(--accent, #006b70);
    outline-offset: 3px;
}
.wiring-step {
    width: auto;
    text-align: left;
}
.button-led-wiring-guide .wiring-step[aria-current='step'] {
    border-color: var(--accent, #006b70);
    background: var(--active, #e0f3f0);
    color: #155654;
    font-weight: 750;
}
.wiring-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
}
.button-led-wiring-guide .wiring-primary {
    border-color: var(--accent, #006b70);
    background: var(--accent, #006b70);
    color: #ffffff;
    font-weight: 750;
}
.button-led-wiring-guide .wiring-quick {
    border-color: var(--accent, #006b70);
    background: #ffffff;
    color: var(--accent, #006b70);
    font-weight: 750;
}
.wiring-sim {
    display: grid;
    gap: 9px;
    padding: 12px 14px;
    border: 1px solid #b8dcd6;
    border-radius: 10px;
    background: #f2faf8;
}
.wiring-sim p {
    margin: 0;
}
.wiring-sim-title {
    font-weight: 750;
}
.wiring-sim-preview {
    color: var(--muted, #4a6374);
    font-size: var(--note-size, 1rem);
}
.wiring-sim-controls {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.wiring-sim-button {
    flex: 1 1 120px;
}
.button-led-wiring-guide .wiring-sim-button[aria-pressed='true'] {
    border-color: var(--accent, #006b70);
    background: var(--accent, #006b70);
    color: #ffffff;
    font-weight: 750;
}
.wiring-sim-status {
    display: grid;
    gap: 4px;
}
.wiring-sim-readout {
    font-weight: 750;
}
.wiring-jump {
    display: none;
    width: fit-content;
    max-width: 100%;
    margin-bottom: 12px;
    padding: 9px 14px;
    border: 1px solid var(--accent, #006b70);
    border-radius: 8px;
    background: #ffffff;
    color: var(--accent, #006b70);
    font-size: var(--control-size, 1.0625rem);
    font-weight: 700;
    text-decoration: none;
}
@media (hover: hover) and (pointer: fine) {
    .button-led-wiring-guide .wiring-step:hover:not([aria-current='step']),
    .button-led-wiring-guide .wiring-sim-button:hover:not([aria-pressed='true']) {
        background: #eaf4f3;
        border-color: #8bbdb8;
    }
    .button-led-wiring-guide .wiring-quick:hover {
        background: var(--active, #e0f3f0);
    }
    .button-led-wiring-guide .wiring-primary:hover {
        background: #00565a;
    }
    .button-led-wiring-guide .wiring-press-overlay:hover {
        border-color: rgba(0, 107, 112, .65);
        background: rgba(0, 107, 112, .1);
    }
    .wiring-jump:hover {
        background: var(--active, #e0f3f0);
    }
}
@container button-led-wiring (max-width: 820px) {
    .wiring-details-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
@container button-led-wiring (max-width: 760px) {
    .wiring-jump {
        display: inline-flex;
        align-items: center;
        min-height: 44px;
    }
}
@media (max-width: 820px) {
    .wiring-details-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
@media (max-width: 760px) {
    .wiring-jump {
        display: inline-flex;
        align-items: center;
        min-height: 44px;
    }
}
</style>
