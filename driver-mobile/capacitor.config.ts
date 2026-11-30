import type { CapacitorConfig } from '@capacitor/cli';

// Carpool test build (CARPOOL_TEST=1): the page may call http://localhost (the laptop, through adb reverse).
const carpoolTest = !!process.env['CARPOOL_TEST'];
// Live reload shell (CARPOOL_LIVE=1, with CARPOOL_TEST): the app loads its screens from the laptop's
// dev server (ng serve on port 8200, reached through adb reverse) instead of the copy inside the APK.
const carpoolLive = carpoolTest && !!process.env['CARPOOL_LIVE'];

const config: CapacitorConfig = {
  appId: 'product.driver.dreamcab',
  appName: 'CABBIES',
  webDir: 'www',
  // Production API and websockets use HTTPS.
  server: {
    cleartext: carpoolTest,
    ...(carpoolLive ? { url: 'http://localhost:8200' } : {}),
    ...(carpoolTest ? { androidScheme: 'http' } : {}),
  },
  plugins: {
    // Page draws behind the phone's button bar; dark icons because every main screen is light.
    SystemBars: {
      insetsHandling: 'css',
      style: 'LIGHT',
    },
    FirebaseAuthentication: {
      skipNativeAuth: false,
      providers: ['google.com'],
    },
  },
};

export default config;
