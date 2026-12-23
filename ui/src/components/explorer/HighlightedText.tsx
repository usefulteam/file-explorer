import { For, Show } from "solid-js";

const escapeRegExp = (value: string) =>
	value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");

export interface TextSegment {
	text: string;
	match: boolean;
}

/** `text` split into runs, marking case-insensitive matches of `query`. */
export function highlightSegments(text: string, query?: string): TextSegment[] {
	if (!query) return [{ text, match: false }];
	const lower = query.toLowerCase();
	return text
		.split(new RegExp(`(${escapeRegExp(query)})`, "gi"))
		.filter(Boolean)
		.map((part) => ({ text: part, match: part.toLowerCase() === lower }));
}

/** Render pre-computed segments, wrapping matches in <mark>. */
export function Segments(props: { segments: TextSegment[] }) {
	return (
		<For each={props.segments}>
			{(segment) => (
				<Show when={segment.match} fallback={segment.text}>
					<mark class="rounded-xs bg-mark-bg px-0.5 text-mark-text">
						{segment.text}
					</mark>
				</Show>
			)}
		</For>
	);
}

/** Renders `text`, wrapping case-insensitive matches of `query` in <mark>. */
export default function HighlightedText(props: {
	text: string;
	query?: string;
}) {
	return (
		<Show when={props.query} fallback={props.text}>
			<Segments segments={highlightSegments(props.text, props.query)} />
		</Show>
	);
}
