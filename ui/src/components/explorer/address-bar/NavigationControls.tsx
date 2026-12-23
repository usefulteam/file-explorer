import { ArrowUp, ChevronLeft, ChevronRight } from "@lucide/solid";
import { __ } from "~/services/i18n";

interface NavigationControlsProps {
	canGoBack: boolean;
	canGoForward: boolean;
	onBack: () => void;
	onForward: () => void;
	onUp: () => void;
}

export default function NavigationControls(props: NavigationControlsProps) {
	return (
		<div
			data-component="NavigationControls"
			class="flex shrink-0 items-center gap-0.5 text-secondary sm:gap-1"
		>
			<button
				type="button"
				disabled={!props.canGoBack}
				onClick={() => props.onBack()}
				class="flex min-h-9 min-w-9 items-center justify-center rounded p-1.5 transition-colors hover:bg-item-hover active:scale-95 disabled:opacity-30 md:min-h-0 md:min-w-0"
				title={__("Back")}
			>
				<ChevronLeft class="h-4 w-4" />
			</button>
			<button
				type="button"
				disabled={!props.canGoForward}
				onClick={() => props.onForward()}
				class="hidden items-center justify-center rounded p-1.5 transition-colors hover:bg-item-hover active:scale-95 disabled:opacity-30 md:flex"
				title={__("Forward")}
			>
				<ChevronRight class="h-4 w-4" />
			</button>
			<button
				type="button"
				onClick={() => props.onUp()}
				class="flex min-h-9 min-w-9 items-center justify-center rounded p-1.5 transition-colors hover:bg-item-hover hover:text-primary active:scale-95 md:min-h-0 md:min-w-0"
				title={__("Up to parent folder")}
			>
				<ArrowUp class="h-4 w-4" />
			</button>
		</div>
	);
}
