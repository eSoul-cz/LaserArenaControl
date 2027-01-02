# LMXControl, the program on the console PC

LMXControl (the repository and protocol call it `lac-agent`) runs on the console PC and replaces the old LMXControl
(the AutoIt program LAC reaches on TCP 8081). LAC drives a console in one of two ways, chosen for each system in
**Nastavení → LG systémy → LMXControl na počítači konzole**:

- **Dosavadní ovládání** (the default): the old LMXControl at the system's console IP. The new one only listens, its
  live feed and result uploads go on.
- **LMXControl**: the new program drives the console.

The two never drive the console at once, and the switch is what says which:

- Moving it to LMXControl first asks the program to replace the old one: it stops it, takes it off the start of
  Windows and keeps it as `LMXControl-old.exe`. The switch moves only when that worked; it can be moved only while the
  program is connected.
- Moving it back is always possible. The program puts the old LMXControl back and starts it; one that is away does so
  when it connects again (`welcome.drive`), and the card says so until then.
- Without LAC, on the console PC: `LMXControl.exe restore-old`. The card then says the console was given back, and
  the program does nothing until the switch is set again.

So the changeover is: install the program (the old one keeps working, the new one listens), look at the live feed and
results, then move the switch. Moving it holds from the next request, without a restart. A newly registered program
and a rotated token start on the previous control. The protocol and the tokens are described in
[src/Agent/README.md](../src/Agent/README.md). The new program can be chosen only for an EVO-6 console; a console of
another type stays on the previous control, and the program can still listen to it.

**After updating LAC** on an installation that drove a console through the program (`FEATURE_AGENTCONTROL=true` in
`.env`): turn the switch on once for that system. Until then LAC drives the console the previous way. The variable is
not read any more.

## The console program

The card stops, starts and restarts the console program (each after a confirmation). The program does it only when no
game is loaded or running and the results are downloaded, closes the console like a person would and never ends it by
force; a question it does not know is left for the person at the PC. The card shows how it ended.

On an EVO-6, **Připravit automatické nastavování módů** closes the console, backs up its database, links the table of
modes (so that LMXControl can change a mode's settings), starts the console and checks it; anything that fails is put
back. `LMXControl.exe modes undo` with the console closed undoes it later.

## Connect a console PC

In the same place open *Připojit počítač konzole*, check the address of LAC as the console PC reaches it (not `localhost`) and download.
Follow the steps shown there on the console PC.
The download registers the program for the system and holds its only token; the program deletes the file once it has read it.
A new download ends the previous token and puts the system back on the previous control; the program shows as not connected until it says hello with the new one.
*Odpojit LMXControl* revokes the token.

The download is the pairing file `LMXControl-pairing.json`, or an archive of it with the program when LAC holds the program of its version (the `386` build, which runs on every supported Windows).

| Variable in `.env` | |
|---|---|
| `LAC_AGENT_RELEASES` | the folder of the program's files, `private/lac-agent` when not set; when set and not readable, the download is refused. The production image sets it to its own folder |
| `LAC_AGENT_PIN` | development only, see below |
| `LAC_AGENT_CA_FILE` | PEM file of the authority of LAC's certificate (or the self-signed certificate), when Windows does not trust it by itself, for example `private/lac-ca.pem`; only its certificates go into the pairing file |

Both paths are as the application sees them (inside its container), relative to the application or absolute.
Restart the application after changing them (`docker compose restart php` on an arena).

## The program's version and its updates

Every LAC has one version of the program that belongs to it, named with the SHA-256 of both builds in `config/console-program.json`.
A console PC's program always moves to that version, to a newer one after LAC is updated and back after LAC goes back; nobody chooses.
While the file names no version (`"version": null`), programs are left as they are.

The production image carries that version: its build fetches both files from the release `v<version>` of lac-agent and stops when the release or a file is missing or a checksum differs.
For that the build needs the secret `composer_auth` (Composer's form, `{"github-oauth":{"github.com":"<token>"}}`) with a token that can read the release; while no version is named it needs none and the image carries no file.
The images are public, so the program in them is too.

Without the image the files lie in a folder named by the version; copy what `build-agent.sh` of lac-agent wrote for it:

```
private/lac-agent/1.1.0/LMXControl-windows-386.exe
private/lac-agent/1.1.0/LMXControl-windows-amd64.exe
```

A file whose SHA-256 is not the one of `config/console-program.json` is never handed out.

### When a console PC gets it

The program restarts to change its version, so LAC asks it only while its console stands by, no result waits on the console PC and no game was loaded from LAC in the last 15 minutes.
Never while a game is loaded, armed, running or its results download.
So that it does not happen in the middle of an evening:

- while no game was played since the program started (or since LAC first saw it behind, which is right after LAC's own update), 3 quiet minutes are enough;
- after a game it takes 2 hours without one.

### When it fails

The settings (LG systems, the console program card) show the running version, the version of this LAC and what stands between them.
A version that does not reach LAC is replaced by the previous one by the program itself.
After any failure LAC does not try again by itself: **Zkusit znovu** asks for one more try, at the next quiet moment.
A new version of LAC starts afresh.
A development build of the program, or one too old to update itself, is said so; connect that console PC again with a new pairing file.

### Development

To hand out your own build, put it in `private/lac-agent/<version>/`, write the version and the checksums into a file like `config/console-program.json` and point `LAC_AGENT_PIN` at it.
Build the program with that `VERSION`: a `dev` build never updates itself.
On the production image the folder is the image's own and `.env` does not change it: set `LAC_AGENT_RELEASES` in the `environment` of the compose file.

## EVO-5 consoles

The program drives an EVO-5 console too, in the one console build it knows; with any other build it presses and sends nothing.

- The console sends no hits, points or powers during a game. The live screens show that a game runs and since when, and say that results come after it.
- The download therefore asks the program for no lists of powers or vests.
- The program loads, starts or stops only when the console's signals agree that it may. Otherwise it does nothing and the message says why.
- After the console program starts, set up the first game on the console.

## What to watch

The settings show whether the program is connected, how many results wait or were refused, the last result and a difference of more than 2 s between the clocks of the two computers.
With the new program chosen and not connected, the new game page says so without being opened.

The download also lets the program read powers, mines and vests that fired no shots yet from the console's lists, for the live screen.
Keep the LMXradio Monitor window open on the console PC: only it shows what players pick up from the minipods.
A console PC connected with an older download gets them by a new download, or by `powers` and `noShots` under `live` in `LMXControl.json`.

Somebody away from the arena learns of it only when LAC exports its state: set `OTEL_EXPORTER_OTLP_ENDPOINT` (and
`OTEL_RESOURCE_ATTRIBUTES=service.namespace=<arena>`) in `.env`, see the README, "OpenTelemetry". The alert rule lives
with the collector, not in LAC. It asks for two things, so that a console PC switched off after closing stays quiet:
the program has been silent for 10 minutes (`lac.agent.silence`), and the system was used after it fell silent
(`lac.system.activity.age`: a game loaded from LAC or a new result file). A game started on the console by hand, whose
result LAC cannot read from a mounted results folder, leaves no such sign.

## Going back to an earlier LAC release

A release without the switch drives a console through the program only with `FEATURE_AGENTCONTROL=true` in `.env`.
Leave that out and it uses the previous control.
