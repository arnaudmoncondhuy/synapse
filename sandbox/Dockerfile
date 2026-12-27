FROM python:3.14.11-slim@sha256:6d1ef73b35eb9aa9e2e268517bc82e2e8ec7a74dbac397b46c70b020331084d0

# numpy pour le calcul, openpyxl pour les tableurs, matplotlib pour les graphiques ; les autres
# lignes sont ce que ces trois-là demandent.
COPY requirements.txt /
RUN pip install --no-cache-dir --no-deps --root-user-action=ignore -r /requirements.txt

COPY --chmod=400 service.py /service.py
ENTRYPOINT ["python", "/service.py"]
