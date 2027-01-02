# The program on the console PC

LAC drives a console in one of two ways, chosen for each system in **Nastavení → LG systémy → Program na PC konzole**:

- **Dosavadní ovládání** (the default): the TCP control app (LaserMaxxControl) at the system's console IP.
- **Nový program**: `lac-agent` running on the console PC.

The switch holds from the next request, without a restart. It can be turned on only while the program is connected, and off at any time.
The program stays connected under either choice, so its live feed and result uploads go on.
Keep LaserMaxxControl installed and running on the console PC: it is the way back.

A newly registered program and a rotated token start on the previous control.
The protocol and the tokens are described in [src/Agent/README.md](../src/Agent/README.md).
The new program can be chosen only for an EVO-6 console; a console of another type stays on the previous control, and the program can still listen to it.

**After updating LAC** on an installation that drove a console through the program (`FEATURE_AGENTCONTROL=true` in `.env`): turn the switch on once for that system.
Until then LAC drives the console the previous way. The variable is not read any more.

## Connect a console PC

In the same place open *Připojit počítač konzole*, check the address of LAC as the console PC reaches it (not `localhost`) and download.
Follow the steps shown there on the console PC.
The download registers the program for the system and holds its only token; the program deletes the file once it has read it.
A new download ends the previous token and puts the system back on the previous control; the program shows as not connected until it says hello with the new one.
*Odpojit program* revokes the token.

The download is the pairing file `lac-agent-pairing.json`, or an archive of it with the program when LAC has the program's binary:

| Variable in `.env` | |
|---|---|
| `LAC_AGENT_PROGRAM` | the program to hand out, `private/lac-agent.exe` when not set; take the Windows build that fits the console PC |
| `LAC_AGENT_CA_FILE` | PEM file of the authority of LAC's certificate (or the self-signed certificate), when Windows does not trust it by itself, for example `private/lac-ca.pem`; only its certificates go into the pairing file |

Both paths are as the application sees them (inside its container), relative to the application or absolute.
Restart the application after changing them (`docker compose restart php` on an arena).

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
A console PC connected with an older download gets them by a new download, or by `powers` and `noShots` under `live` in `lac-agent.json`.

Somebody away from the arena learns of it only when LAC exports its state: set `OTEL_EXPORTER_OTLP_ENDPOINT` (and
`OTEL_RESOURCE_ATTRIBUTES=service.namespace=<arena>`) in `.env`, see the README, "OpenTelemetry". The alert rule lives
with the collector, not in LAC. It asks for two things, so that a console PC switched off after closing stays quiet:
the program has been silent for 10 minutes (`lac.agent.silence`), and the system was used after it fell silent
(`lac.system.activity.age`: a game loaded from LAC or a new result file). A game started on the console by hand, whose
result LAC cannot read from a mounted results folder, leaves no such sign.

## Going back to an earlier LAC release

A release without the switch drives a console through the program only with `FEATURE_AGENTCONTROL=true` in `.env`.
Leave that out and it uses the previous control.
