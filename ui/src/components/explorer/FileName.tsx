import { Show } from "solid-js";
import {
	highlightSegments,
	Segments,
	type TextSegment,
} from "./HighlightedText";

/** Names shorter than this are never split. */
const MIN_SPLIT_LENGTH = 16;
/** Characters of the stem kept visible before the extension. */
const TAIL_STEM_CHARS = 6;
/** Longer "extensions" are not treated as one. */
const MAX_EXT_CHARS = 10;

/**
 * Where the always-visible tail of `name` starts: the extension plus a few characters before it
 * (`Quarterly report for the board, final v3.pdf` keeps `nal v3.pdf`). Returns `name.length`
 * when the name is too short to be worth splitting.
 */
export function tailStart(name: string): number {
	if (name.length < MIN_SPLIT_LENGTH) return name.length;
	const dot = name.lastIndexOf(".");
	const extLength =
		dot > 0 && name.length - dot <= MAX_EXT_CHARS ? name.length - dot : 0;
	// Never give the tail more than half the name, so the start stays recognisable.
	let start = Math.max(
		name.length - extLength - TAIL_STEM_CHARS,
		Math.ceil(name.length / 2),
	);
	// Don't split a surrogate pair (emoji and other astral characters).
	const code = name.charCodeAt(start);
	if (code >= 0xdc00 && code <= 0xdfff) start--;
	return start;
}

/** Split segments at `index` (a character offset into their joined text). */
function splitSegments(
	segments: TextSegment[],
	index: number,
): [TextSegment[], TextSegment[]] {
	const head: TextSegment[] = [];
	const tail: TextSegment[] = [];
	let offset = 0;
	for (const segment of segments) {
		const end = offset + segment.text.length;
		if (end <= index) head.push(segment);
		else if (offset >= index) tail.push(segment);
		else {
			head.push({ ...segment, text: segment.text.slice(0, index - offset) });
			tail.push({ ...segment, text: segment.text.slice(index - offset) });
		}
		offset = end;
	}
	return [head, tail];
}

// `white-space: pre` keeps spaces at the split point (nowrap would collapse them).
const PRE = { "white-space": "pre" } as const;

/**
 * A file or folder name that fits its container on one line. Long names are shortened in the
 * middle, so the extension (and the end, where versions and dates usually are) stays visible:
 * `Quarterly report for the bo… final.pdf`. The full name is the tooltip.
 *
 * `wrap` instead allows up to two lines (grid tiles), breaking anywhere if needed.
 */
export default function FileName(props: {
	name: string;
	query?: string;
	/** Tooltip, instead of the full name. */
	title?: string;
	wrap?: boolean;
	class?: string;
}) {
	const parts = () => {
		const segments = highlightSegments(props.name, props.query);
		return splitSegments(segments, tailStart(props.name));
	};

	return (
		<Show
			when={!props.wrap}
			fallback={
				<span
					data-component="FileName"
					title={props.title ?? props.name}
					class={`line-clamp-2 wrap-anywhere ${props.class ?? ""}`}
				>
					<Segments segments={highlightSegments(props.name, props.query)} />
				</span>
			}
		>
			<span
				data-component="FileName"
				title={props.title ?? props.name}
				class={`flex min-w-0 overflow-hidden ${props.class ?? ""}`}
			>
				<span class="min-w-0 overflow-hidden text-ellipsis" style={PRE}>
					<Segments segments={parts()[0]} />
				</span>
				<Show when={parts()[1].length > 0}>
					<span class="shrink-0" style={PRE}>
						<Segments segments={parts()[1]} />
					</span>
				</Show>
			</span>
		</Show>
	);
}
