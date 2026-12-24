<script setup>
import { computed } from 'vue';
import { GRID, boxOf, columnX, laneTop, pathOf, routeOf } from '@/processMaps';

/**
 * A swimlane process map: one band per actor, a phase strip across the top,
 * numbered steps and the arrows between them, with the same steps listed as a
 * table underneath for anyone who would rather read than trace.
 *
 * The maps themselves live in processMaps.js; this only draws one. Colours are
 * the app's own tokens through fill-/stroke- utilities, so a map reads as part
 * of TRAINS rather than a picture pasted into it, and the five box styles mean
 * the same thing on every map: a person acting, TRAINS acting on its own, a good
 * outcome, a stop, and something optional or outside the system.
 *
 * Marker ids are prefixed with `id` because a guide shows several maps on one
 * page, and an arrowhead defined inside a section that is folded away (a
 * display:none ancestor) does not render for a map that refers to it.
 */
const props = defineProps({
    map: { type: Object, required: true },
    /** Unique on the page — used to prefix the arrowhead definitions. */
    id: { type: String, required: true },
    /** The step table under the map, folded by default. */
    steps: { type: Boolean, default: true },
});

const height = computed(() => GRID.PHASE_H + GRID.LANE_H * props.map.lanes.length);
const marker = (kind) => `${props.id}-${kind ?? 'arrow'}`;

const phases = computed(() =>
    props.map.phases.map(([label, from, to], index) => {
        const x0 = columnX(from) - GRID.COL_W / 2;
        const x1 = Math.min(columnX(to) + GRID.COL_W / 2, GRID.WIDTH);

        return { label, x: x0, width: x1 - x0, mid: (x0 + x1) / 2, alt: index % 2 === 1 };
    })
);

const lanes = computed(() =>
    props.map.lanes.map((lane, index) => {
        const lines = [...lane.name.map((text) => ({ text, name: true })), ...lane.role.map((text) => ({ text, name: false }))];
        const mid = laneTop(index) + GRID.LANE_H / 2;
        const first = mid - ((lines.length - 1) * 16) / 2 + 4;

        return { y: laneTop(index), alt: index % 2 === 1, lines: lines.map((line, i) => ({ ...line, y: first + i * 16 })) };
    })
);

const nodes = computed(() =>
    Object.entries(props.map.nodes).map(([key, node]) => {
        const box = boxOf(node);
        const ys = node.lines.length === 1 ? [box.cy + 5] : [box.cy - 3, box.cy + 13];

        return { key, ...node, box, lineYs: node.kind === 'diamond' ? ys.map((y) => y + 4) : ys };
    })
);

const edges = computed(() =>
    props.map.edges.map((edge, index) => {
        const { points, label } = routeOf(props.map, edge);

        return { key: index, ...edge, d: pathOf(points), labelAt: label };
    })
);

const NODE_CLASS = {
    system: 'fill-csc-blue-tint stroke-csc-blue',
    ok: 'fill-success-soft stroke-success',
    bad: 'fill-danger-soft stroke-danger',
    dash: 'fill-white stroke-csc-ink-subtle',
    diamond: 'fill-white stroke-csc-blue',
};
const EDGE_CLASS = { ok: 'stroke-success', bad: 'stroke-danger' };
const ARROW_CLASS = { arrow: 'fill-csc-ink-subtle', ok: 'fill-success', bad: 'fill-danger' };
const EDGE_LABEL_CLASS = { ok: 'fill-success font-semibold not-italic', bad: 'fill-danger font-semibold not-italic' };

const who = (lane) => lane.name.join(' ').replace(/\s+\/\s+/, ' / ');

const legend = [
    { label: 'Action by a person', swatch: 'border-csc-blue bg-white' },
    { label: 'Done by TRAINS on its own', swatch: 'border-csc-blue bg-csc-blue-tint' },
    { label: 'Successful outcome', swatch: 'border-success bg-success-soft' },
    { label: 'Stops or ends early', swatch: 'border-danger bg-danger-soft' },
    { label: 'Optional, or outside TRAINS', swatch: 'border-dashed border-csc-ink-subtle bg-white' },
];
</script>

<template>
    <figure class="space-y-3">
        <!--
            Wider than a phone, deliberately: a swimlane squeezed to 360px is
            unreadable, so it keeps its proportions and scrolls sideways inside
            its own frame while the page around it does not.
        -->
        <div
            tabindex="0"
            role="region"
            :aria-label="`${map.title} process map`"
            class="overflow-x-auto rounded-xl border border-csc-line bg-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue print:overflow-visible"
        >
            <svg
                :viewBox="`0 0 ${GRID.WIDTH} ${height}`"
                class="block h-auto w-full min-w-245 font-sans"
                role="img"
                :aria-label="`${map.title}: a process map showing who does each step. The same steps are listed in the table below it.`"
            >
                <defs>
                    <marker
                        v-for="kind in ['arrow', 'ok', 'bad']"
                        :id="marker(kind)"
                        :key="kind"
                        viewBox="0 0 10 10"
                        refX="9"
                        refY="5"
                        markerWidth="7"
                        markerHeight="7"
                        orient="auto-start-reverse"
                    >
                        <path :class="ARROW_CLASS[kind]" d="M0,0 L10,5 L0,10 z" />
                    </marker>
                </defs>

                <g v-for="phase in phases" :key="phase.label">
                    <rect
                        :class="phase.alt ? 'fill-csc-blue-deep' : 'fill-csc-blue'"
                        :x="phase.x"
                        y="0"
                        :width="phase.width"
                        :height="GRID.PHASE_H"
                    />
                    <text
                        class="fill-white text-[12px] font-semibold tracking-widest"
                        :x="phase.mid"
                        y="22"
                        text-anchor="middle"
                    >
                        {{ phase.label }}
                    </text>
                </g>

                <rect
                    v-for="(lane, index) in lanes"
                    :key="`band-${index}`"
                    :class="lane.alt ? 'fill-white' : 'fill-csc-blue-tint/35'"
                    x="0"
                    :y="lane.y"
                    :width="GRID.WIDTH"
                    :height="GRID.LANE_H"
                />
                <rect class="fill-csc-blue-tint" x="0" :y="GRID.PHASE_H" :width="GRID.LABEL_W" :height="height - GRID.PHASE_H" />
                <line
                    v-for="(lane, index) in lanes.slice(1)"
                    :key="`rule-${index}`"
                    class="stroke-csc-line"
                    x1="0"
                    :y1="lane.y"
                    :x2="GRID.WIDTH"
                    :y2="lane.y"
                />
                <line class="stroke-csc-line" :x1="GRID.LABEL_W" :y1="GRID.PHASE_H" :x2="GRID.LABEL_W" :y2="height" />
                <g v-for="(lane, index) in lanes" :key="`label-${index}`">
                    <text
                        v-for="line in lane.lines"
                        :key="line.text"
                        x="16"
                        :y="line.y"
                        :class="line.name ? 'fill-csc-blue-deep text-[14px] font-semibold' : 'fill-csc-ink-muted text-[11.5px]'"
                    >
                        {{ line.text }}
                    </text>
                </g>

                <g v-for="edge in edges" :key="`edge-${edge.key}`">
                    <path
                        class="fill-none"
                        :class="EDGE_CLASS[edge.kind] ?? 'stroke-csc-ink-subtle'"
                        stroke-width="1.6"
                        :stroke-dasharray="edge.dash ? '5 4' : null"
                        :d="edge.d"
                        :marker-end="`url(#${marker(edge.kind)})`"
                    />
                    <text
                        v-if="edge.label"
                        class="text-[11px] italic"
                        :class="EDGE_LABEL_CLASS[edge.kind] ?? 'fill-csc-ink-subtle'"
                        :x="edge.labelAt[0]"
                        :y="edge.labelAt[1]"
                    >
                        {{ edge.label }}
                    </text>
                </g>

                <g v-for="node in nodes" :key="node.key">
                    <path
                        v-if="node.kind === 'diamond'"
                        :class="NODE_CLASS.diamond"
                        stroke-width="1.5"
                        :d="`M${node.box.cx},${node.box.top} L${node.box.right},${node.box.cy} L${node.box.cx},${node.box.bottom} L${node.box.left},${node.box.cy} Z`"
                    />
                    <rect
                        v-else
                        :class="NODE_CLASS[node.kind] ?? 'fill-white stroke-csc-blue'"
                        stroke-width="1.5"
                        :stroke-dasharray="node.kind === 'dash' ? '5 4' : null"
                        :x="node.box.left"
                        :y="node.box.top"
                        :width="node.box.w"
                        :height="node.box.h"
                        rx="8"
                    />
                    <text
                        v-if="node.n"
                        class="fill-csc-blue text-[10.5px] font-bold"
                        :x="node.kind === 'diamond' ? node.box.cx - 4 : node.box.left + 8"
                        :y="node.kind === 'diamond' ? node.box.top + 17 : node.box.top + 13"
                    >
                        {{ node.n }}
                    </text>
                    <text
                        v-for="(line, i) in node.lines"
                        :key="line"
                        class="fill-csc-ink text-[12.5px] font-medium"
                        :x="node.box.cx"
                        :y="node.lineYs[i]"
                        text-anchor="middle"
                    >
                        {{ line }}
                    </text>
                </g>
            </svg>
        </div>

        <figcaption class="flex flex-wrap gap-x-5 gap-y-2 text-xs text-csc-ink-muted">
            <span v-for="item in legend" :key="item.label" class="inline-flex items-center gap-2">
                <i class="inline-block h-3 w-5 rounded-sm border-[1.5px]" :class="item.swatch" aria-hidden="true" />
                {{ item.label }}
            </span>
        </figcaption>

        <details v-if="steps" class="group rounded-xl border border-csc-line bg-white">
            <summary
                class="flex cursor-pointer items-center justify-between gap-3 rounded-xl px-4 py-3 text-sm font-semibold text-csc-ink hover:bg-csc-blue-tint/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                Step by step — who does what
                <span class="text-xs font-normal text-csc-ink-subtle group-open:hidden">Show</span>
                <span class="hidden text-xs font-normal text-csc-ink-subtle group-open:inline">Hide</span>
            </summary>
            <!--
                A framed grid: an outer rounded border, hairline rules between
                every row and column, and a heavier rule under the header. The
                lines are the lightest token so they organise the table without
                turning it into a spreadsheet; the frame's rounding comes from
                the wrapper clipping a collapsed table, which is the only way a
                bordered table gets rounded corners.
            -->
            <div class="border-t border-csc-line p-3 sm:p-4">
                <div class="overflow-x-auto rounded-lg border border-csc-line">
                    <table class="w-full min-w-160 border-collapse text-left text-sm">
                        <thead class="bg-csc-blue-tint text-xs tracking-wide text-csc-blue-deep uppercase">
                            <tr class="border-b-2 border-csc-blue/25">
                                <th scope="col" class="w-16 border-r border-csc-line px-4 py-3 text-center font-semibold">Step</th>
                                <th scope="col" class="border-r border-csc-line px-4 py-3 font-semibold">Who</th>
                                <th scope="col" class="border-r border-csc-line px-4 py-3 font-semibold">What happens</th>
                                <th scope="col" class="px-4 py-3 font-semibold">What TRAINS enforces</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="node in nodes"
                                :key="`row-${node.key}`"
                                class="border-b border-csc-line transition-colors duration-150 last:border-b-0 hover:bg-csc-blue-tint/40"
                                :class="node.n ? 'even:bg-csc-mist/50' : 'bg-danger-soft/50'"
                            >
                                <td class="border-r border-csc-line px-4 py-3 text-center align-top">
                                    <span
                                        v-if="node.n"
                                        class="inline-flex size-6 items-center justify-center rounded-full bg-csc-blue text-2xs font-bold text-white tabular-nums"
                                    >
                                        {{ node.n }}
                                    </span>
                                    <span v-else class="text-xs font-semibold text-danger" title="Ends the process early">—</span>
                                </td>
                                <td class="border-r border-csc-line px-4 py-3 align-top font-medium whitespace-nowrap text-csc-ink">
                                    {{ who(map.lanes[node.l]) }}
                                </td>
                                <td class="border-r border-csc-line px-4 py-3 align-top leading-relaxed text-csc-ink">
                                    {{ node.what }}
                                    <span
                                        v-if="node.status"
                                        class="mt-1.5 block w-fit rounded-full border border-csc-blue/20 bg-csc-blue-tint px-2 py-0.5 text-2xs font-semibold text-csc-blue"
                                    >
                                        {{ node.status }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 align-top leading-relaxed text-csc-ink-muted">{{ node.control || '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </details>
    </figure>
</template>
