# The program on the console PC

LAC drives a console in one of two ways, chosen for each system in **Nastavení → LG systémy → Program na PC konzole**:

- **Dosavadní ovládání** (the default): the TCP control app (LaserMaxxControl) at the system's console IP.
- **Nový program**: `lac-agent` running on the console PC.

The switch holds from the next request, without a restart. It can be turned on only while the program is connected, and off at any time.
The program stays connected under either choice, so its live feed and result uploads go on.
Keep LaserMaxxControl installed and running on the console PC: it is the way back.

A newly registered program and a rotated token start on the previous control.
The protocol and the tokens are described in [src/Agent/README.md](../src/Agent/README.md).

## What to watch

The settings show whether the program is connected, how many results wait or were refused, the last result and a difference of more than 2 s between the clocks of the two computers.
With the new program chosen and not connected, the new game page says so without being opened.

## Going back to an earlier LAC release

A release without the switch drives a console through the program only with `FEATURE_AGENTCONTROL=true` in `.env`.
Leave that out and it uses the previous control.
