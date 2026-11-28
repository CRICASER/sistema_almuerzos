import React, { useEffect, useRef, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Camera, CheckCircle2, Loader2, ScanLine, Trash2 } from 'lucide-react';
import { Html5Qrcode } from 'html5-qrcode';
import {
  CanjeData,
  CanjearQRInputSchema,
  CanjeResponseSchema,
} from '../schemas/reserva.schema';
import { useCsrfToken } from '../hooks/useCsrfToken';
import { apiUrl } from '../lib/rutas';

type Props = {
  csrfTokenProp?: string;
};

type CanjeApiResponse = {
  success: boolean;
  data?: unknown;
  error?: string;
  code?: string;
};

const REGION_ID = 'qr-scanner-region';

/**
 * CanjeCocinaScanner: componente para personal de cocina/administración.
 * - Entrada rápida para pegar token firmado.
 * - Escaneo con html5-qrcode que inyecta el texto leído en el textarea.
 * - POST /api/v1/canjear.php con body JSON { qr_signed_token }.
 * - Token CSRF obtenido dinamicamente via useCsrfToken().
 * - Valida respuesta con CanjeResponseSchema.safeParse.
 *
 * Identidad visual: tarjeta blanca rounded-xl con borde #CBD5E1 y sombra
 * suave; titulo en #0B3B1E, accion principal en verde #2e7d32 y resultados
 * en tarjetas suaves (verde para exito, rojo para error), igual que
 * login.php y assets/css/estilos.css. El token firmado se conserva en
 * font-mono porque es un codigo de maquina, no texto de lectura.
 */
const CanjeCocinaScanner: React.FC<Props> = ({ csrfTokenProp }) => {
  const [token, setToken] = useState('');
  const [resultado, setResultado] = useState<CanjeData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [scannerActivo, setScannerActivo] = useState(false);
  const scannerRef = useRef<Html5Qrcode | null>(null);
  const { csrfToken, isLoading: csrfLoading, refetchCsrf } = useCsrfToken();

  /**
   * Resuelve el token CSRF a usar en el POST. Si todavia no esta cargado,
   * fuerza su obtencion antes de enviar la peticion.
   */
  const resolverTokenCsrf = async (): Promise<string> => {
    if (csrfTokenProp && csrfTokenProp.trim() !== '') {
      return csrfTokenProp.trim();
    }

    if (csrfToken && csrfToken.trim() !== '') {
      return csrfToken;
    }

    return refetchCsrf();
  };

  const mutation = useMutation<CanjeData, Error, string>({
    mutationFn: async (qrSignedToken: string): Promise<CanjeData> => {
      setError(null);

      const parsedInput = CanjearQRInputSchema.safeParse({ qr_signed_token: qrSignedToken });
      if (!parsedInput.success) {
        throw new Error('Ingrese un token QR firmado válido.');
      }

      const csrf = await resolverTokenCsrf();

      const resp = await fetch(apiUrl('canjear.php'), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrf,
        },
        body: JSON.stringify({ qr_signed_token: parsedInput.data.qr_signed_token }),
      });

      const text = await resp.text();
      let json: unknown;
      try {
        json = JSON.parse(text || '{}');
      } catch {
        throw new Error('Respuesta inválida del servidor');
      }

      const parsed = CanjeResponseSchema.safeParse(json);
      if (!parsed.success) {
        const errMsg = (json as CanjeApiResponse)?.error ?? 'Respuesta no conforme';
        throw new Error(String(errMsg));
      }

      if (!parsed.data.success) {
        const err = parsed.data.error ?? 'Error en canje';
        throw new Error(err);
      }

      const data = parsed.data.data;
      if (!data) throw new Error('Datos de canje ausentes');

      return data;
    },
    onSuccess: (data) => {
      setResultado(data);
      setToken('');
    },
    onError: (err) => {
      setResultado(null);
      setError(err.message);
    },
  });

  const loading = mutation.isPending;

  useEffect(() => {
    return () => {
      const scanner = scannerRef.current;
      scannerRef.current = null;
      if (scanner && scanner.isScanning) {
        try {
          scanner.stop();
        } catch {
          // Ignorar errores de teardown del escaner.
        }
      }
      if (scanner) {
        try {
          scanner.clear();
        } catch {
          // Ignorar errores de teardown del escaner.
        }
      }
    };
  }, []);

  const detenerEscaner = () => {
    const scanner = scannerRef.current;
    scannerRef.current = null;
    if (scanner) {
      if (scanner.isScanning) {
        try {
          scanner.stop();
        } catch {
          // Ignorar errores de detension del escaner.
        }
      }
      try {
        scanner.clear();
      } catch {
        // Ignorar errores de limpieza del escaner.
      }
    }
    setScannerActivo(false);
  };

  const iniciarEscaner = async () => {
    setError(null);
    setResultado(null);

    try {
      const scanner = new Html5Qrcode(REGION_ID);
      scannerRef.current = scanner;

      await scanner.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 250, height: 250 } },
        (decodedText) => {
          setToken(decodedText);
          detenerEscaner();
        },
        () => undefined,
      );

      setScannerActivo(true);
    } catch (err) {
      scannerRef.current = null;
      setError(err instanceof Error ? err.message : 'No se pudo iniciar el escáner QR.');
    }
  };

  const limpiar = () => {
    setToken('');
    setError(null);
    setResultado(null);
  };

  const formatConsecutivo = (n: number) => `#${String(n).padStart(3, '0')}`;

  const botonSecundario =
    'inline-flex items-center gap-2 rounded-lg border border-[#CBD5E1] bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2';

  return (
    <section className="mx-auto max-w-xl p-6">
      <div className="rounded-xl border border-[#CBD5E1] bg-white p-6 shadow-sm">
        <h2 className="mb-4 flex items-center gap-2 text-xl font-semibold text-[#0B3B1E]">
          <ScanLine aria-hidden="true" className="text-[#2e7d32]" />
          Canje · Cocina / Administración
        </h2>

        <label htmlFor="qr-token" className="mb-2 block text-sm font-medium text-slate-700">
          Token QR firmado
        </label>
        <textarea
          id="qr-token"
          value={token}
          onChange={(e) => setToken(e.target.value)}
          rows={4}
          className="mb-3 w-full rounded-lg border border-[#CBD5E1] bg-white p-3 font-mono text-sm text-slate-800 placeholder:text-slate-400 focus:border-[#2e7d32] focus:outline-none focus:ring-2 focus:ring-[#2e7d32]/30"
          placeholder="token.firma..."
        />

        {csrfLoading && (
          <div
            role="status"
            className="mb-4 rounded-lg border border-[#CBD5E1] bg-[#f2f8f3] px-4 py-3 text-sm text-slate-700"
          >
            <strong className="font-semibold text-[#0B3B1E]">Estado:</strong>{' '}
            <span>Obteniendo token de seguridad...</span>
          </div>
        )}

        <div className="flex flex-wrap gap-3">
          <button
            type="button"
            onClick={() => mutation.mutate(token)}
            disabled={loading || token.trim() === ''}
            className="inline-flex items-center gap-2 rounded-lg bg-[#2e7d32] px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-[#1b5e20] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
          >
            {loading ? (
              <Loader2 className="animate-spin" size={16} aria-hidden="true" />
            ) : (
              <CheckCircle2 size={16} aria-hidden="true" />
            )}
            {loading ? 'Procesando...' : 'Validar y Canjear'}
          </button>

          {!scannerActivo ? (
            <button type="button" onClick={() => void iniciarEscaner()} className={botonSecundario}>
              <Camera size={16} aria-hidden="true" />
              Escanear QR
            </button>
          ) : (
            <button type="button" onClick={() => detenerEscaner()} className={botonSecundario}>
              Detener escáner
            </button>
          )}

          <button type="button" onClick={limpiar} className={botonSecundario}>
            <Trash2 size={16} aria-hidden="true" />
            Limpiar
          </button>
        </div>

        <div id={REGION_ID} className="mt-4 w-full" />

        {error && (
          <div
            role="alert"
            className="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900"
          >
            <strong className="font-semibold">Error:</strong> {error}
          </div>
        )}

        {resultado && (
          <div className="mt-4 rounded-lg border border-green-200 bg-green-50 p-4 text-[#0B3B1E]">
            <div className="text-base font-semibold">Listo para entrega</div>
            <div className="mt-1 text-sm text-slate-600">
              Reserva ID: <span className="font-medium text-[#0B3B1E]">{resultado.reservaId}</span>
            </div>
            <div className="text-sm text-slate-600">
              Consecutivo:{' '}
              <span className="font-mono font-semibold text-[#0B3B1E]">
                {formatConsecutivo(resultado.consecutivo)}
              </span>
            </div>
            <div className="text-sm text-slate-600">
              Operación realizada: <span className="font-medium text-[#0B3B1E]">{resultado.nuevoEstado}</span>
            </div>
            <div className="text-sm text-slate-600">Hora: {resultado.timestamp}</div>
          </div>
        )}
      </div>
    </section>
  );
};

export default CanjeCocinaScanner;
