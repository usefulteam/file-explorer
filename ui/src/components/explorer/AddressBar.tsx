import { Info } from "@lucide/solid";
import type { Breadcrumb } from "~/types/explorer";
import NavigationControls from "./address-bar/NavigationControls";
import PathBreadcrumbs from "./address-bar/PathBreadcrumbs";
import SearchBar from "./address-bar/SearchBar";
import { __ } from "~/services/i18n";

interface AddressBarProps {
	breadcrumbs: Breadcrumb[];
	canGoBack: boolean;
	canGoForward: boolean;
	onBack: () => void;
	onForward: () => void;
	onUp: () => void;
	onNavigate: (id: string) => void;
	onNavigateToPath: (path: string) => Promise<boolean>;
	onRefresh: () => void;
	searchQuery: string;
	onSearch: (query: string) => void;
	isPreviewOpen: boolean;
	onTogglePreview: () => void;
}

export default function AddressBar(props: AddressBarProps) {
	return (
		<header
			data-component="AddressBar"
			class="relative flex h-12 shrink-0 items-center gap-1 overflow-hidden border-b border-base-border bg-toolbar px-2 py-1.5 shadow-xs transition-colors select-none sm:gap-2"
		>
			<NavigationControls
				canGoBack={props.canGoBack}
				canGoForward={props.canGoForward}
				onBack={props.onBack}
				onForward={props.onForward}
				onUp={props.onUp}
			/>

			<PathBreadcrumbs
				breadcrumbs={props.breadcrumbs}
				onNavigate={props.onNavigate}
				onNavigateToPath={props.onNavigateToPath}
				onRefresh={props.onRefresh}
			/>

			<SearchBar query={props.searchQuery} onSearch={props.onSearch} />

			<div class="mx-1 hidden h-6 w-px bg-base-border md:block" />

			<button
				type="button"
				onClick={() => props.onTogglePreview()}
				class={`hidden items-center justify-center rounded-md p-2 transition-colors md:flex ${
					props.isPreviewOpen
						? "bg-item-selected text-accent"
						: "text-secondary hover:bg-item-hover hover:text-primary"
				}`}
				title={__("Toggle Details Pane")}
			>
				<Info class="h-4 w-4" />
			</button>
		</header>
	);
}
