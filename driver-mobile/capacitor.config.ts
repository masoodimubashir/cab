import type { CapacitorConfig } from '@capacitor/cli';

const config: CapacitorConfig = {
  appId: 'product.driver.dreamcab',
  appName: 'CABBIES',
  webDir: 'www',
  // Production API and websockets use HTTPS.
  server: {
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
  },
};

export default config;
