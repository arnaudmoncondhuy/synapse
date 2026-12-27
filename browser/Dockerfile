FROM python:3.14-slim@sha256:6d1ef73b35eb9aa9e2e268517bc82e2e8ec7a74dbac397b46c70b020331084d0 AS python

# Le relais : l'utilisateur 10002 tient sa prise dans un dossier fermé au groupe de Chromium.
FROM python AS relay
RUN install -d -o 10002 -g 10001 -m 705 /run/browser-relay
COPY --chmod=444 relay.py /relay.py
USER 10002:10002
ENTRYPOINT ["python", "/relay.py"]

# Chromium sans écran, tel que son éditeur le publie. ./update.sh change ces deux lignes et l'image de base.
FROM python AS chromium
ARG CHROMIUM_VERSION=159.0.8154.112
ARG CHROMIUM_SHA256=698e182d4e1144476a76e1453057a7cd8b4a5532270ff8813942df620b02a802
ADD --checksum=sha256:${CHROMIUM_SHA256} https://storage.googleapis.com/chrome-for-testing-public/${CHROMIUM_VERSION}/linux64/chrome-headless-shell-linux64.zip /chromium.zip
RUN python -m zipfile -e /chromium.zip / \
    && chmod 755 /chrome-headless-shell-linux64/chrome-headless-shell

FROM python AS browser
# Les bibliothèques que Chromium charge, et des polices. Les pilotes graphiques (mesa, llvm), que
# libgbm1 réclame et que Chromium n'ouvre pas sans carte graphique, sont retirés.
RUN apt-get update \
    && apt-get install -y --no-install-recommends fontconfig-config fonts-liberation libasound2t64 libatk-bridge2.0-0t64 \
        libatk1.0-0t64 libatspi2.0-0t64 libdbus-1-3 libgbm1 libglib2.0-0t64 libnss3 libudev1 libx11-6 \
        libxcb1 libxcomposite1 libxdamage1 libxext6 libxfixes3 libxkbcommon0 libxrandr2 \
    && dpkg --purge --force-depends mesa-libgallium libllvm19 \
    && rm -rf /var/lib/apt/lists/*
COPY --from=chromium /chrome-headless-shell-linux64 /chromium
COPY --chmod=400 service.py reader.js /
ENTRYPOINT ["python", "/service.py"]
