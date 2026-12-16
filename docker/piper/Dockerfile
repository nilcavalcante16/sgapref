# Voz do painel (SGAPref - Prefeitura de Pereira Barreto)
# Piper TTS com voz em português do Brasil, só na rede interna do compose.
# O SGA pede o áudio da chamada a este serviço e guarda o resultado em cache.
#
# Build (na raiz do repositório):
#   docker build -f docker/piper/Dockerfile -t sgapref-piper:latest docker/piper
#
# Fica à parte da imagem do SGA porque o Piper (onnxruntime) não roda em Alpine.

FROM python:3.12-slim

ARG PIPER_VERSION=1.9.2
# cadu: escolhida ouvindo na TV (2026-12-16); a faber engolia "á" e o último "um"
ARG PIPER_VOICE=pt_BR-cadu-medium

ENV PIPER_VOICE=${PIPER_VOICE}

RUN pip install --no-cache-dir "piper-tts[http]==${PIPER_VERSION}" \
    && mkdir -p /voices \
    && python -m piper.download_voices --download-dir /voices "${PIPER_VOICE}" \
    && useradd --system --no-create-home piper

USER piper
EXPOSE 5000

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:5000/health', timeout=4)" || exit 1

CMD ["sh", "-c", "exec python -m piper.http_server --host 0.0.0.0 --port 5000 --data-dir /voices -m \"$PIPER_VOICE\""]
