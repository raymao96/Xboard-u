import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@/index.css';
import '@/i18n';

async function bootstrap() {
  if (import.meta.env.DEV && import.meta.env.VITE_MOCK === '1') {
    const { installLoginLogsMock } = await import('@/mocks/loginLogsMock');
    installLoginLogsMock();
  }

  const { default: App } = await import('@/App');

  createRoot(document.getElementById('root')!).render(
    <StrictMode>
      <App />
    </StrictMode>,
  );
}

void bootstrap();
