import DraggableGrid from '../../components/draggableGrid';
import {fetchPost, ResponseError} from '../../includes/apiClient';
import {startLoading, stopLoading} from '../../loaders';
import {triggerNotificationError} from '../../includes/notifications';
import {addSystemVests, deleteVest} from '../../api/endpoints/settings/systems';

export default function initSystemsSettings() {
	(document.querySelectorAll('.vest') as NodeListOf<HTMLDivElement>).forEach(initVest);
	initConsolePrograms();

	// Init draggable elements
	document.querySelectorAll<HTMLDivElement>('.vests-layout').forEach(initGrid);

	const newSystemForm = document.getElementById('new-system-form') as HTMLFormElement;
	if (newSystemForm) {
		newSystemForm.addEventListener('submit', e => {
			e.preventDefault();
			const data = new FormData(newSystemForm);
			startLoading();
			fetchPost(newSystemForm.action, data)
				.then(() => {
					window.location.reload();
				})
				.catch((e) => {
					stopLoading(false);
					triggerNotificationError(e);
				});
		});
	}

	for (const tab of document.querySelectorAll<HTMLDivElement>('.system-tab')) {
		const id = parseInt(tab.dataset.id);

		const addVestCount = tab.querySelector<HTMLInputElement>('.add-vests-count');
		const addVests = tab.querySelector<HTMLButtonElement>('.add-vests');
		if (addVests && addVestCount) {
			addVests.addEventListener('click', () => {
				startLoading();
				addSystemVests(id, addVestCount.valueAsNumber)
					.then(() => {
						window.location.reload();
					})
					.catch(async (e) => {
						stopLoading(false);
						await triggerNotificationError(e);
					});
			});
		}
	}
}

/** The program on the console PC: which control it is, its pairing file and disconnecting it. */
function initConsolePrograms(): void {
	// The address the page is open at is the usual one for the console PC too; "localhost" never is.
	if (!['localhost', '127.0.0.1', '[::1]'].includes(window.location.hostname)) {
		document.querySelectorAll<HTMLInputElement>('.program-lac-url').forEach(input => {
			input.value ||= window.location.origin;
		});
	}

	document.querySelectorAll<HTMLElement>('[data-console-version]').forEach(watchConsoleVersion);

	document.querySelectorAll<HTMLFormElement>('.console-program-form').forEach(form => {
		form.addEventListener('submit', async e => {
			e.preventDefault();
			if (form.dataset.confirm && !confirm(form.dataset.confirm)) {
				return;
			}
			const data = new FormData(form, e.submitter);
			startLoading();
			try {
				if (form.hasAttribute('data-download')) {
					await download(form.action, data);
				} else {
					await fetchPost(form.action, data);
				}
				const url = new URL(window.location.href);
				url.searchParams.set('system', form.dataset.system);
				window.location.replace(url);
			} catch (error) {
				stopLoading(false);
				await triggerNotificationError(error);
			}
		});
	});
}

/** While a chosen version is not running yet, the card asks what became of it, without reloading the page. */
function watchConsoleVersion(box: HTMLElement): void {
	if (!box.querySelector('[data-pending]')) {
		return;
	}
	const timer = window.setInterval(async () => {
		if (document.hidden) {
			return;
		}
		try {
			const response = await fetch(box.dataset.consoleVersion, {headers: {Accept: 'text/html'}});
			if (!response.ok) {
				return;
			}
			box.innerHTML = await response.text();
		} catch {
			return; // LAC is away for a moment, the next round asks again
		}
		const state = box.querySelector<HTMLElement>('.console-program-version-state');
		const agent = box.closest('.console-program')?.querySelector('.console-program-agent');
		if (agent && state?.dataset.agent) {
			agent.textContent = state.dataset.agent;
		}
		if (!state?.hasAttribute('data-pending')) {
			window.clearInterval(timer);
		}
	}, 5000);
}

/** Saves the file the form's action answers with. */
async function download(action: string, data: FormData): Promise<void> {
	const response = await fetch(action, {method: 'POST', body: data, headers: {Accept: 'application/json'}});
	if (!response.ok) {
		throw new ResponseError(response);
	}
	const link = document.createElement('a');
	link.href = URL.createObjectURL(await response.blob());
	link.download = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] ?? 'lac-agent-pairing.json';
	link.click();
	// The browser takes the content before the page is loaded again.
	await new Promise(resolve => setTimeout(resolve, 500));
	URL.revokeObjectURL(link.href);
}

function initGrid(wrapper : HTMLDivElement) {
	const grid = wrapper.querySelector<HTMLDivElement>('.vest-grid');
	const columnsInput = wrapper.querySelector<HTMLInputElement>('.columns-input');
	const rowsInput = wrapper.querySelector<HTMLInputElement>('.rows-input');
	const draggable = new DraggableGrid(grid, columnsInput.valueAsNumber, rowsInput.valueAsNumber);

	columnsInput.addEventListener('input', () => {
		draggable.updateColumns(columnsInput.valueAsNumber);
	});
	rowsInput.addEventListener('input', () => {
		draggable.updateRows(rowsInput.valueAsNumber);
	});
}

/**
 *
 * @param dom {Element}
 */
function initVest(dom: HTMLDivElement): void {
	const vestId = parseInt(dom.dataset.id);
	const statusSwitches = dom.querySelectorAll<HTMLInputElement>('.vest-status');
	statusSwitches.forEach(input => {
		input.addEventListener('change', () => {
			switch (input.value) {
				case 'ok':
					dom.classList.add('bg-success');
					dom.classList.remove('bg-warning', 'bg-danger');
					break;
				case 'playable':
					dom.classList.add('bg-warning');
					dom.classList.remove('bg-success', 'bg-danger');
					break;
				case 'broken':
					dom.classList.add('bg-danger');
					dom.classList.remove('bg-warning', 'bg-success');
					break;
			}
		});
	});
	const typeSwitches = dom.querySelectorAll<HTMLInputElement>('.vest-type');
	const vestIcon = dom.querySelector<HTMLSpanElement>('.icon .vest-type');
	const gunIcon = dom.querySelector<HTMLSpanElement>('.icon .gun-type');
	if (vestIcon && gunIcon) {
		typeSwitches.forEach(input => {
			input.addEventListener('change', () => {
				switch (input.value) {
					case 'vest':
						vestIcon.classList.remove('d-none');
						gunIcon.classList.add('d-none');
						break;
					case 'gun':
						vestIcon.classList.add('d-none');
						gunIcon.classList.remove('d-none');
						break;
				}
			});
		});
	}

	const deleteBtn = dom.querySelector<HTMLButtonElement>('.delete');
	if (deleteBtn) {
		deleteBtn.addEventListener('click', () => {
			if (!confirm(deleteBtn.dataset.confirm)) {
				return;
			}

			startLoading();
			deleteVest(vestId)
				.then(() => {
					window.location.reload();
				})
				.catch(async (e) => {
					stopLoading(false);
					await triggerNotificationError(e);
				});
		});
	}
}