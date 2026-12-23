import { createSignal, Show } from "solid-js";
import { config } from "~/services/config";
import { fileService } from "~/services/file-service";
import { notify, notifyError } from "~/services/notify";
import { FileType, type FileSystemItem } from "~/types/explorer";
import { __ } from "~/services/i18n";

const BITS = ["r", "w", "x"] as const;

/** `755` → `rwxr-xr-x`. */
const symbolic = (mode: string) =>
	[...mode.padStart(3, "0").slice(-3)]
		.map((digit) =>
			BITS.map((bit, i) => ((Number(digit) >> (2 - i)) & 1 ? bit : "-")).join(
				"",
			),
		)
		.join("");

interface PermissionsEditorProps {
	item: FileSystemItem;
	onChanged: () => void;
}

export default function PermissionsEditor(props: PermissionsEditorProps) {
	// The parent re-creates this component per item (keyed), so initial values are fine.
	const isDir = props.item.type === FileType.FOLDER;
	const [isEditing, setIsEditing] = createSignal(false);
	const [mode, setMode] = createSignal(
		props.item.mode ?? (isDir ? "755" : "644"),
	);
	const [recursive, setRecursive] = createSignal(false);
	const [fileMode, setFileMode] = createSignal("644");
	const [isSaving, setIsSaving] = createSignal(false);

	const valid = (value: string) => /^[0-7]{3}$/.test(value);
	const canApply = () =>
		valid(mode()) && (!recursive() || valid(fileMode())) && !isSaving();

	const apply = async () => {
		setIsSaving(true);
		try {
			await fileService.chmodItem(
				props.item.id,
				mode(),
				isDir && recursive() ? fileMode() : undefined,
			);
			notify(__("Permissions updated."));
			setIsEditing(false);
			props.onChanged();
		} catch (error) {
			notifyError(error);
		} finally {
			setIsSaving(false);
		}
	};

	const input = (
		value: () => string,
		set: (v: string) => void,
		label: string,
	) => (
		<input
			type="text"
			inputmode="numeric"
			maxlength={3}
			aria-label={label}
			value={value()}
			onInput={(e) => set(e.currentTarget.value.replace(/[^0-7]/g, ""))}
			class={`w-14 rounded border bg-address px-1.5 py-0.5 font-mono text-xs text-primary outline-none focus:border-accent ${
				valid(value()) ? "border-base-border" : "border-red-500"
			}`}
		/>
	);

	return (
		<div data-component="PermissionsEditor" class="space-y-2">
			<div class="flex items-center gap-2">
				<span class="font-mono tabular-nums">{props.item.mode ?? "—"}</span>
				<Show when={props.item.mode}>
					{(m) => (
						<span class="font-mono text-xs text-secondary">
							{symbolic(m())}
						</span>
					)}
				</Show>
				<Show when={!isEditing() && config.can.chmod && props.item.mode}>
					<button
						type="button"
						onClick={() => setIsEditing(true)}
						class="ml-auto rounded px-1.5 py-0.5 text-xs font-medium text-accent hover:bg-item-hover"
					>
						{__("Change")}
					</button>
				</Show>
			</div>
			<Show when={isEditing()}>
				<div class="space-y-2 rounded-md border border-base-border bg-sidebar p-2.5 text-xs font-normal whitespace-normal">
					<label class="flex items-center justify-between gap-2">
						<span class="text-secondary">
							{isDir ? __("Folder mode") : __("Mode")}
						</span>
						{input(mode, setMode, __("Mode"))}
					</label>
					<Show when={isDir}>
						<label class="flex items-center gap-2 text-secondary">
							<input
								type="checkbox"
								checked={recursive()}
								onChange={(e) => setRecursive(e.currentTarget.checked)}
							/>
							{__("Apply to everything inside")}
						</label>
						<Show when={recursive()}>
							<label class="flex items-center justify-between gap-2">
								<span class="text-secondary">{__("File mode")}</span>
								{input(fileMode, setFileMode, __("File mode"))}
							</label>
						</Show>
					</Show>
					<div class="flex justify-end gap-2 pt-1">
						<button
							type="button"
							onClick={() => setIsEditing(false)}
							class="rounded-md px-2.5 py-1 text-primary hover:bg-item-hover"
						>
							{__("Cancel")}
						</button>
						<button
							type="button"
							disabled={!canApply()}
							onClick={() => void apply()}
							class="rounded-md bg-accent px-2.5 py-1 font-medium text-accent-text hover:bg-accent-hover disabled:opacity-50"
						>
							{isSaving() ? __("Applying...") : __("Apply")}
						</button>
					</div>
				</div>
			</Show>
		</div>
	);
}
