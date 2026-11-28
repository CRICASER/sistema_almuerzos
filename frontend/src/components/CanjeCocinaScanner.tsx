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

  return (
    <section className="p-6 max-w-xl mx-auto">
      <div className="bg-[#FFFF00] border-4 border-black shadow-[4px_4px_0px_0px_#000000] p-6 font-mono">
        <h2 className="text-xl font-bold text-black mb-4 flex items-center gap-2">
          <ScanLine aria-hidden="true" />
          Canje · Cocina / Administración
        </h2>

        <label htmlFor="qr-token" className="block mb-2 text-black">
          Token QR firmado
        </label>
        <textarea
          id="qr-token"
          value={token}
          onChange={(e) => setToken(e.target.value)}
          rows={4}
          className="w-full p-2 border-4 border-black mb-3 font-mono"
          placeholder="token.firma..."
        />

        {csrfLoading && (
          <div role="status" className="mb-4 p-3 border-4 border-black bg-white text-black">
            <strong>ESTADO:</strong> <span>Obteniendo token de seguridad...</span>
          </div>
        )}

        <div className="flex flex-wrap gap-3">
          <button
            type="button"
            onClick={() => mutation.mutate(token)}
            disabled={loading || token.trim() === ''}
            className="flex items-center gap-2 px-4 py-2 bg-black text-white font-bold border-4 border-black disabled:opacity-60 disabled:cursor-not-allowed"
          >
            {loading ? (
              <Loader2 className="animate-spin" size={16} aria-hidden="true" />
            ) : (
              <CheckCircle2 size={16} aria-hidden="true" />
            )}
            {loading ? 'Procesando...' : 'Validar y Canjear'}
          </button>

          {!scannerActivo ? (
            <button
              type="button"
              onClick={() => void iniciarEscaner()}
              className="flex items-center gap-2 px-4 py-2 bg-white text-black font-bold border-4 border-black"
            >
              <Camera size={16} aria-hidden="true" />
              Escanear QR
            </button>
          ) : (
            <button
              type="button"
              onClick={() => detenerEscaner()}
              className="px-4 py-2 bg-white text-black font-bold border-4 border-black"
            >
              Detener escáner
            </button>
          )}

          <button
            type="button"
            onClick={limpiar}
            className="flex items-center gap-2 px-4 py-2 bg-white text-black font-bold border-4 border-black"
          >
            <Trash2 size={16} aria-hidden="true" />
            Limpiar
          </button>
        </div>

        <div id={REGION_ID} className="mt-4 w-full" />

        {error && (
          <div role="alert" className="mt-4 p-3 border-4 border-black bg-red-500 text-white">
            <strong>ERROR:</strong> {error}
          </div>
        )}

        {resultado && (
          <div className="mt-4 p-4 border-4 border-black bg-green-400 text-black">
            <div className="text-lg font-bold">LISTO PARA ENTREGA</div>
            <div>Reserva ID: {resultado.reservaId}</div>
            <div>Consecutivo: {formatConsecutivo(resultado.consecutivo)}</div>
            <div>Operación realizada: {resultado.nuevoEstado}</div>
            <div>Hora: {resultado.timestamp}</div>
          </div>
        )}
      </div>
    </section>
  );
};

export default CanjeCocinaScanner;
