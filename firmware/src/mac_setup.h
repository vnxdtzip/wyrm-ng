#pragma once

namespace rg {

class SettingsStore;

// When RG_RANDOMIZE_MAC is enabled, overrides the base MAC with a
// locally-administered random MAC (generated once and persisted in NVS) before
// Wi-Fi starts, so every interface derives from it and device_uid is stable.
// No-op when RG_RANDOMIZE_MAC is 0. Call after SettingsStore::begin() and
// before initIdentity().
void applyLocalMac(SettingsStore &store);

}  // namespace rg
