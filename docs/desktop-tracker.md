---
title: Desktop tracker
description: How the Windows app finds games, records sessions and uploads them.
order: 2
---

The tracker runs in the Windows tray. Closing its window only hides it. To exit completely, choose **Quit** in the tray menu.

## Finding games

The tracker scans for games from Epic Games, GOG, Ubisoft Connect, Battle.net, EA, Riot and the Xbox app, and looks in common games folders. Steam games are skipped.

To add a game by hand, open **Library**, click **+ Add games**, then pick a running program or browse to its `.exe`.

## Renaming or removing a game

Click a game's card in **Library**.

- **Rename:** your play history moves to the new name. If you already have a game with that name, the two are merged.
- **Remove game:** the tracker stops recording it. Your history stays unless you also tick the option to delete it, which can't be undone.

## How sessions are recorded

- The tracker checks for running games every 5 seconds. You can change this in **Settings**.
- Progress is saved on your PC every minute, so a crash or power cut loses about a minute at most.
- Sessions shorter than 30 seconds are ignored.
- If the PC sleeps, the session ends. A new one starts if the game is still running when it wakes.
- Nothing is uploaded while you play. The session is sent after the game closes, and retried later if you are offline.

## Refused sessions

If the server refuses a session, **Status** lists it with the reason. Fix the cause, then click **Retry**. Refused sessions stay on your PC and don't count in your playtime until they upload.

| Reason | What to do |
| --- | --- |
| It ended in the future | Correct your PC's clock, and retry once that time has passed |
| Longer than 7 days | It can't be uploaded. Click **Dismiss** to take it off the list |
| Game name not accepted | Rename the game in **Library**, then retry |
| Saved in a different account | Click **Dismiss**, or sign in to that account and retry |

## Playtime in the library

The library shows the playtime saved in your account, plus sessions on this PC that haven't uploaded yet. After you change your history on the website, click **Sync now** in **Status** to update it.

## Settings

- **Start Game Tracker when Windows starts** is off by default.
- **Open data folder** shows where the tracker keeps its files, `%APPDATA%\GameTracker`.

## Updating

When a new version is available, the tracker offers the download. Choose **Quit** in the tray menu, replace the old `game-tracker.exe` with the new one, and open it.

## Disconnecting a PC

On the website, open **Tracker setup** and click **Disconnect** next to the PC.
