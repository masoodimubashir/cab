import type { CapacitorConfig } from '@capacitor/cli';
import { KeyboardResize } from '@capacitor/keyboard';

const config: CapacitorConfig = {
  appId: 'product.customer.dreamcab',
  appName: 'DREAMCABS',
  webDir: 'www',
  // Production API and websockets use HTTPS. Keep the existing local WebView
  // origin so stored sessions survive upgrades; it is not a remote API URL.
  server: {
    androidScheme: 'http',
    cleartext: false,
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
    Keyboard: {
      resize: KeyboardResize.None,
      resizeOnFullScreen: false,
    },
  },
};

export default config;
